<?php

namespace App\Services\Cfdi;

use App\Mail\CfdiTimbradaMail;
use App\Models\CfdiInvoice;
use App\Models\Customer;
use App\Models\Transaction;
use App\Services\Cfdi\Pac\PacManager;
use App\Support\CfdiCatalogs;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class CfdiInvoiceService
{
    public function __construct(
        private CfdiCalculator $calculator,
        private CfdiXmlBuilder $xmlBuilder,
        private PacManager $pac,
    ) {}

    private function emisor(): array
    {
        $emisor = config('cfdi.emisor');
        $rfc = strtoupper(trim((string) ($emisor['rfc'] ?? '')));
        if ($rfc === '') {
            throw ValidationException::withMessages([
                'emisor' => 'Falta configurar el RFC del emisor (CFDI_EMISOR_RFC en el entorno).',
            ]);
        }
        // Emisor mal configurado = todo CFDI rechazado por el PAC:
        // se detecta aquí, no al timbrar.
        $errores = [];
        if (! CfdiCatalogs::rfcValido($rfc) || CfdiCatalogs::esRfcGenerico($rfc)) {
            $errores[] = 'CFDI_EMISOR_RFC no es un RFC válido del emisor.';
        }
        if (trim((string) ($emisor['nombre'] ?? '')) === '') {
            $errores[] = 'Falta CFDI_EMISOR_NOMBRE (razón social de la constancia).';
        }
        if (! array_key_exists((string) ($emisor['regimen'] ?? ''), CfdiCatalogs::REGIMENES)) {
            $errores[] = 'CFDI_EMISOR_REGIMEN no es un régimen SAT válido.';
        } elseif (! CfdiCatalogs::regimenCorrespondeARfc((string) $emisor['regimen'], $rfc)) {
            $errores[] = 'CFDI_EMISOR_REGIMEN no corresponde al tipo de persona del RFC emisor.';
        }
        if (! preg_match('/^\d{5}$/', (string) ($emisor['lugar_expedicion'] ?? ''))) {
            $errores[] = 'CFDI_LUGAR_EXPEDICION debe ser el código postal de 5 dígitos de la sucursal.';
        }
        if ($errores) {
            throw ValidationException::withMessages(['emisor' => implode(' ', $errores)]);
        }

        return [
            'emisor_rfc' => $rfc,
            'emisor_nombre' => trim((string) $emisor['nombre']),
            'emisor_regimen' => (string) $emisor['regimen'],
            'lugar_expedicion' => (string) $emisor['lugar_expedicion'],
        ];
    }

    private function nextFolio(string $serie): string
    {
        // Lock de la última factura de la serie: dos cajas facturando a
        // la vez no pueden sacar el mismo folio. La migración
        // 2026_12_22_001300 pone unique(serie, folio) como red final.
        CfdiInvoice::where('serie', $serie)->orderByDesc('id')->lockForUpdate()->first();
        $max = CfdiInvoice::where('serie', $serie)->max('folio');

        return (string) (((int) $max) + 1);
    }

    /**
     * Factura CFDI individual de una remisión (documento de venta).
     * $receptor: rfc, nombre, regimen, cp, uso_cfdi, email?
     */
    public function createFromTransaction(Transaction $transaction, array $receptor, array $options = []): CfdiInvoice
    {
        $receptor = $this->normalizeReceptor($receptor);
        $this->validateReceptor($receptor);
        [$metodoPago, $formaPago] = $this->validateMetodoFormaPago(
            $options['metodo_pago'] ?? 'PUE',
            $options['forma_pago'] ?? null,
            $transaction,
        );

        return DB::transaction(function () use ($transaction, $receptor, $options, $metodoPago, $formaPago) {
            // Lock de la remisión: autofactura y caja a la vez no pueden
            // generar dos facturas de la misma venta.
            $transaction = Transaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            $this->assertTransactionInvoiceable($transaction);
            $calc = $this->calculator->fromTransaction($transaction);
            $this->assertCalculoValido($calc, (float) $transaction->grand_total);
            $serie = config('cfdi.serie', 'A');
            $invoice = CfdiInvoice::create([
                ...$this->emisor(),
                'transaction_id' => $transaction->id,
                'customer_id' => $transaction->customer_id,
                'warehouse_id' => $transaction->warehouse_id,
                'created_by' => $options['created_by'] ?? null,
                'tipo' => 'I',
                'es_global' => false,
                'serie' => $serie,
                'folio' => $this->nextFolio($serie),
                'fecha' => now(),
                'receptor_rfc' => $receptor['rfc'],
                'receptor_nombre' => $receptor['nombre'],
                'receptor_regimen' => $receptor['regimen'],
                'receptor_cp' => $receptor['cp'],
                'receptor_email' => $receptor['email'] ?? null,
                'uso_cfdi' => $receptor['uso_cfdi'],
                'metodo_pago' => $metodoPago,
                'forma_pago' => $formaPago,
                'moneda' => 'MXN',
                'subtotal' => $calc['subtotal'],
                'descuento' => 0,
                'total_impuestos_trasladados' => $calc['impuestos'],
                'total' => $calc['total'],
                'status' => 'pendiente_timbrar',
            ]);
            $invoice->items()->createMany($calc['items']);
            $this->saveCustomerFiscalData($transaction, $receptor);

            return $this->generateXmlAndStamp($invoice);
        });
    }

    /**
     * Factura global del periodo: remisiones pagadas sin factura
     * individual ni global previa, a RFC genérico XAXX010101000,
     * uso S01, régimen 616. La periodicidad manda el rango real
     * (diario/semanal/quincenal/mensual/bimestral) que contiene a
     * $fecha; antes una "mensual" solo agrupaba un día.
     */
    public function createGlobal(string $fecha, string $periodicidad = '01', ?int $warehouseId = null, ?int $createdBy = null): CfdiInvoice
    {
        if (! array_key_exists($periodicidad, CfdiCatalogs::PERIODICIDADES_GLOBAL)) {
            throw ValidationException::withMessages(['periodicidad' => 'Periodicidad de factura global no válida.']);
        }
        $date = Carbon::parse($fecha)->startOfDay();
        if ($date->gt(now()->startOfDay())) {
            throw ValidationException::withMessages(['fecha' => 'La factura global no puede ser de una fecha futura.']);
        }
        [$desde, $hasta, $meses] = $this->globalPeriod($date, $periodicidad);

        return DB::transaction(function () use ($date, $desde, $hasta, $meses, $periodicidad, $warehouseId, $createdBy) {
            // Dentro de la transacción y con lock: dos globales a la vez
            // no pueden tomar las mismas remisiones.
            $tickets = Transaction::query()
                // Día de cobro (paid_at): un crédito cobrado hoy entra a
                // la global de hoy aunque la venta sea de otro día.
                ->whereRaw('DATE(COALESCE(paid_at, created_at)) BETWEEN ? AND ?', [$desde, $hasta])
                ->where('payment_status', 'paid')
                ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
                ->whereDoesntHave('cfdiInvoice', fn ($q) => $q->where('status', '!=', 'cancelada'))
                ->whereDoesntHave('cfdiGlobalInvoices')
                ->with('details.product')
                ->lockForUpdate()
                ->get();

            if ($tickets->isEmpty()) {
                throw ValidationException::withMessages([
                    'fecha' => 'No hay remisiones pagadas sin facturar en ese periodo.',
                ]);
            }
            // Un concepto por ticket y grupo fiscal (clave 01010101):
            // se conserva ObjetoImp y tasa de cada parte del ticket.
            // Antes todo se forzaba a 02 y las ventas 01 se perdían
            // (global en $0 si todas eran 01); 03/04 se desglosaban mal.
            $lines = [];
            $grand = 0.0;
            foreach ($tickets as $ticket) {
                $calc = $this->calculator->fromTransaction($ticket);
                $groups = [];
                foreach ($calc['items'] as $item) {
                    $key = $item['objeto_imp'].'|'.number_format((float) $item['tax_rate'], 6, '.', '');
                    $groups[$key] ??= ['objeto_imp' => $item['objeto_imp'], 'tax_rate' => (float) $item['tax_rate'], 'gross' => 0.0];
                    $groups[$key]['gross'] = round($groups[$key]['gross'] + (float) $item['importe'] + (float) $item['tax_importe'], 2);
                }
                if (! $groups && (float) $ticket->grand_total > 0) {
                    // Ticket sin partidas: no perderlo de la global.
                    $groups['02|0.160000'] = ['objeto_imp' => '02', 'tax_rate' => 0.16, 'gross' => (float) $ticket->grand_total];
                }
                foreach ($groups as $group) {
                    if ($group['gross'] <= 0) {
                        continue;
                    }
                    $lines[] = [
                        'clave_prod_serv' => '01010101',
                        'cantidad' => 1,
                        'clave_unidad' => 'ACT',
                        'descripcion' => "Venta remisión {$ticket->invoice}",
                        'objeto_imp' => $group['objeto_imp'],
                        'tax_rate' => $group['tax_rate'],
                        'gross' => $group['gross'],
                    ];
                }
                $grand += (float) $ticket->grand_total;
            }
            if (! $lines || $grand <= 0) {
                throw ValidationException::withMessages([
                    'fecha' => 'Las remisiones del periodo suman $0: no hay nada que facturar en global.',
                ]);
            }
            $calc = $this->calculator->calculate($lines, $grand);
            $this->assertCalculoValido($calc, $grand);
            $serie = config('cfdi.serie_global', 'G');
            $invoice = CfdiInvoice::create([
                ...$this->emisor(),
                'warehouse_id' => $warehouseId,
                'created_by' => $createdBy,
                'tipo' => 'I',
                'es_global' => true,
                'serie' => $serie,
                'folio' => $this->nextFolio($serie),
                'fecha' => now(),
                'receptor_rfc' => 'XAXX010101000',
                'receptor_nombre' => 'PUBLICO EN GENERAL',
                'receptor_regimen' => '616',
                'receptor_cp' => config('cfdi.emisor.lugar_expedicion'),
                'uso_cfdi' => 'S01',
                'metodo_pago' => 'PUE',
                // Forma de pago de la que se recibió el mayor monto
                // (guía de llenado CFDI), no siempre efectivo.
                'forma_pago' => $this->formaPagoMayorMonto($tickets),
                'moneda' => 'MXN',
                'subtotal' => $calc['subtotal'],
                'total_impuestos_trasladados' => $calc['impuestos'],
                'total' => $calc['total'],
                'global_periodicidad' => $periodicidad,
                'global_meses' => $meses,
                'global_anio' => (int) $date->format('Y'),
                'status' => 'pendiente_timbrar',
            ]);
            $invoice->items()->createMany($calc['items']);
            foreach ($tickets as $ticket) {
                DB::table('cfdi_global_tickets')->insert([
                    'cfdi_invoice_id' => $invoice->id,
                    'transaction_id' => $ticket->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $this->generateXmlAndStamp($invoice);
        });
    }

    /**
     * Documentos REP vivos (no cancelados) de una factura: son los únicos
     * que cuentan contra el saldo y la parcialidad.
     */
    private function livePaymentDocuments(int $relatedInvoiceId)
    {
        return DB::table('cfdi_payment_documents')
            ->join('cfdi_payments', 'cfdi_payments.id', '=', 'cfdi_payment_documents.cfdi_payment_id')
            ->join('cfdi_invoices', 'cfdi_invoices.id', '=', 'cfdi_payments.cfdi_invoice_id')
            ->where('cfdi_payment_documents.related_invoice_id', $relatedInvoiceId)
            ->where('cfdi_invoices.status', '!=', 'cancelada');
    }

    /** Complemento de pago (REP) para una factura PPD timbrada. */
    public function registerPayment(CfdiInvoice $related, array $data, ?int $createdBy = null): CfdiInvoice
    {
        return DB::transaction(function () use ($related, $data, $createdBy) {
            // Lock de la factura relacionada: dos REP simultáneos no pueden
            // pasarse del saldo entre los dos.
            $related = CfdiInvoice::whereKey($related->id)->lockForUpdate()->firstOrFail();

            if ($related->tipo !== 'I' || $related->metodo_pago !== 'PPD') {
                throw ValidationException::withMessages([
                    'factura' => 'El complemento de pago solo aplica a facturas de ingreso PPD.',
                ]);
            }
            if (! $related->isTimbrada()) {
                throw ValidationException::withMessages([
                    'factura' => 'El complemento de pago solo se emite sobre una factura timbrada (con UUID); esta está en estado '.$related->status.'.',
                ]);
            }

            $formaPago = (string) ($data['forma_pago'] ?? '03');
            if (! array_key_exists($formaPago, CfdiCatalogs::FORMAS_PAGO) || $formaPago === '99') {
                throw ValidationException::withMessages([
                    'forma_pago' => 'Forma de pago del complemento no válida (99 Por definir no aplica a un pago recibido).',
                ]);
            }
            $fechaPago = isset($data['fecha_pago']) && $data['fecha_pago'] !== ''
                ? Carbon::parse($data['fecha_pago'])
                : now();
            if ($fechaPago->gt(now()->endOfDay())) {
                throw ValidationException::withMessages(['fecha_pago' => 'La fecha de pago no puede ser futura.']);
            }
            $data['forma_pago'] = $formaPago;
            $data['fecha_pago'] = $fechaPago;

            $monto = round((float) $data['monto'], 2);
            // Saldo sin REP cancelados: cancelar un REP libera su monto.
            $pagadoPrevio = (float) $this->livePaymentDocuments($related->id)
                ->sum('cfdi_payment_documents.imp_pagado');
            $saldoAnt = round((float) $related->total - $pagadoPrevio, 2);
            if ($monto <= 0 || $monto > $saldoAnt + 0.01) {
                throw ValidationException::withMessages([
                    'monto' => "El monto debe ser mayor a 0 y no pasar del saldo insoluto ({$saldoAnt}).",
                ]);
            }
            $parcialidad = $this->livePaymentDocuments($related->id)->count() + 1;

            // Desglose por tasa: el pago se reparte proporcionalmente entre
            // los grupos fiscales de la factura (16%, 0%, 01/03/04) y cada
            // tasa 02 lleva su propio traslado. Antes se mezclaba todo en
            // una tasa inventada (~6.8% en una factura 16+0).
            $groups = [];
            foreach ($related->items()->get() as $item) {
                $key = $item->objeto_imp.'|'.number_format((float) $item->tax_rate, 6, '.', '');
                $groups[$key] ??= ['objeto_imp' => $item->objeto_imp, 'tax_rate' => (float) $item->tax_rate, 'gross' => 0.0];
                $groups[$key]['gross'] = round($groups[$key]['gross'] + (float) $item->importe + (float) $item->tax_importe, 2);
            }
            if (! $groups) {
                $groups['02|0.160000'] = ['objeto_imp' => '02', 'tax_rate' => 0.16, 'gross' => (float) $related->total];
            }
            $totalGross = array_sum(array_column($groups, 'gross'));
            $taxes = [];
            $allocated = 0.0;
            $keys = array_keys($groups);
            foreach ($keys as $i => $key) {
                $group = $groups[$key];
                $share = $i === count($keys) - 1
                    ? round($monto - $allocated, 2)
                    : round($monto * ($totalGross > 0 ? $group['gross'] / $totalGross : 1 / count($keys)), 2);
                $allocated = round($allocated + $share, 2);
                if ($group['objeto_imp'] === '02' && $share > 0) {
                    $base = round($share / (1 + $group['tax_rate']), 2);
                    $taxes[] = [
                        'tax_rate' => $group['tax_rate'],
                        'tax_base' => $base,
                        'tax_importe' => round($share - $base, 2),
                    ];
                }
            }
            // ObjetoImpDR: 02 si alguna parte desglosa; si no, 03 cuando la
            // factura es 03 y 01 en los demás casos (01/04 no desglosan).
            $objetoImpDr = $taxes ? '02'
                : (collect($groups)->contains('objeto_imp', '03') ? '03' : '01');

            $serie = config('cfdi.serie', 'A');
            $invoice = CfdiInvoice::create([
                ...$this->emisor(),
                'receptor_email' => $related->receptor_email,
                'customer_id' => $related->customer_id,
                'warehouse_id' => $related->warehouse_id,
                'created_by' => $createdBy,
                'tipo' => 'P',
                'serie' => $serie,
                'folio' => $this->nextFolio($serie),
                'fecha' => now(),
                'receptor_rfc' => $related->receptor_rfc,
                'receptor_nombre' => $related->receptor_nombre,
                'receptor_regimen' => $related->receptor_regimen,
                'receptor_cp' => $related->receptor_cp,
                'uso_cfdi' => 'CP01',
                'metodo_pago' => 'PUE',
                'forma_pago' => null,
                'moneda' => 'XXX',
                'subtotal' => 0,
                'total' => 0,
                'status' => 'pendiente_timbrar',
            ]);
            $payment = $invoice->payments()->create([
                'fecha_pago' => $data['fecha_pago'] ?? now(),
                'forma_pago' => $data['forma_pago'] ?? '03',
                'moneda' => 'MXN',
                'monto' => $monto,
                'num_operacion' => $data['num_operacion'] ?? null,
            ]);
            $document = $payment->documents()->create([
                'related_invoice_id' => $related->id,
                'uuid_documento' => $related->uuid,
                'serie' => $related->serie,
                'folio' => $related->folio,
                'moneda' => 'MXN',
                'num_parcialidad' => $parcialidad,
                'imp_saldo_ant' => $saldoAnt,
                'imp_pagado' => $monto,
                'imp_saldo_insoluto' => round($saldoAnt - $monto, 2),
                'objeto_imp' => $objetoImpDr,
                // Campos legacy de un solo traslado: sumas del desglose y
                // tasa solo cuando hay una sola; el detalle vive en
                // cfdi_payment_document_taxes.
                'tax_rate' => count($taxes) === 1 ? $taxes[0]['tax_rate'] : 0,
                'tax_base' => round(array_sum(array_column($taxes, 'tax_base')), 2),
                'tax_importe' => round(array_sum(array_column($taxes, 'tax_importe')), 2),
            ]);
            foreach ($taxes as $tax) {
                DB::table('cfdi_payment_document_taxes')->insert([
                    'cfdi_payment_document_id' => $document->id,
                    ...$tax,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $this->generateXmlAndStamp($invoice);
        });
    }

    public function cancel(CfdiInvoice $invoice, string $motivo, ?string $folioSustitucion = null): CfdiInvoice
    {
        if (! array_key_exists($motivo, CfdiCatalogs::MOTIVOS_CANCELACION)) {
            throw ValidationException::withMessages(['motivo' => 'Motivo de cancelación SAT no válido.']);
        }
        if ($motivo === '01' && empty($folioSustitucion)) {
            throw ValidationException::withMessages([
                'folio_sustitucion' => 'El motivo 01 requiere el UUID de la factura que sustituye.',
            ]);
        }
        if (! empty($folioSustitucion)
            && ! preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', trim($folioSustitucion))) {
            throw ValidationException::withMessages([
                'folio_sustitucion' => 'El folio de sustitución debe ser un UUID válido.',
            ]);
        }
        $folioSustitucion = $folioSustitucion ? strtoupper(trim($folioSustitucion)) : null;
        // Estado fresco con lock: cancelar dos veces a la vez no pasa.
        $invoice = CfdiInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        if ($invoice->status === 'cancelada') {
            throw ValidationException::withMessages(['factura' => 'La factura ya está cancelada.']);
        }
        // Con REP vivos no se cancela la factura relacionada: primero se
        // cancelan los complementos. Cancelar un REP en sí sí se permite
        // (libera el saldo de su factura).
        if ($invoice->tipo === 'I' && $this->livePaymentDocuments($invoice->id)->exists()) {
            throw ValidationException::withMessages([
                'factura' => 'La factura tiene complementos de pago (REP) vigentes; cancélalos primero.',
            ]);
        }

        // Solo una factura timbrada se cancela ante el SAT vía PAC.
        // Sin timbrar (pendiente/error) es anular el borrador local y
        // liberar las remisiones de la global: no se le pide nada al
        // PAC, así funciona igual con driver real sin credenciales.
        $result = $invoice->isTimbrada()
            ? $this->pac->driver()->cancel($invoice, $motivo, $folioSustitucion)
            : ['status' => 'cancelada', 'response' => ['local' => true, 'mensaje' => 'Sin timbrar: anulación local, sin efecto ante el SAT'], 'error' => null];
        if ($result['status'] !== 'cancelada') {
            $invoice->update(['pac_error' => $result['error'], 'pac_response' => $result['response']]);
            throw ValidationException::withMessages(['pac' => $result['error']]);
        }

        DB::transaction(function () use ($invoice, $motivo, $folioSustitucion, $result) {
            // Liberar remisiones de la global para poder refacturarlas.
            DB::table('cfdi_global_tickets')->where('cfdi_invoice_id', $invoice->id)->delete();
            $invoice->update([
                'status' => 'cancelada',
                'cancel_motivo' => $motivo,
                'cancel_folio_sustitucion' => $folioSustitucion,
                'cancelled_at' => now(),
                'pac_response' => $result['response'],
                'pac_error' => null,
            ]);
        });

        return $invoice->fresh();
    }

    /** Reintenta timbrar (cuando ya haya PAC) una factura pendiente. */
    public function retryStamp(CfdiInvoice $invoice): CfdiInvoice
    {
        if ($invoice->status !== 'pendiente_timbrar' && $invoice->status !== 'error') {
            throw ValidationException::withMessages(['factura' => 'Solo se puede timbrar una factura pendiente.']);
        }

        return $this->generateXmlAndStamp($invoice);
    }

    private function generateXmlAndStamp(CfdiInvoice $invoice): CfdiInvoice
    {
        $this->assertSatClaves($invoice);
        $xml = $this->xmlBuilder->build($invoice->fresh(['items', 'payments.documents']));
        try {
            $result = $this->pac->driver()->stamp($invoice, $xml);
        } catch (\Throwable $e) {
            // Un PAC caído no debe tumbar la factura ya generada:
            // queda en error con el motivo y se reintenta el timbrado.
            $result = [
                'status' => 'error', 'uuid' => null, 'xml_timbrado' => null,
                'response' => ['driver' => $this->pac->driverName()],
                'error' => 'Error del PAC al timbrar: '.$e->getMessage(),
            ];
        }
        $invoice->update([
            'xml' => $xml,
            'status' => $result['status'],
            'uuid' => $result['uuid'],
            'xml_timbrado' => $result['xml_timbrado'],
            'pac_driver' => $this->pac->driverName(),
            'pac_response' => $result['response'],
            'pac_error' => $result['error'],
        ]);
        $invoice = $invoice->fresh(['items', 'payments.documents']);
        if ($invoice->isTimbrada() && $invoice->receptor_email) {
            $this->sendTimbradaMail($invoice);
        }

        return $invoice;
    }

    /** Envía XML timbrado + PDF al correo del receptor (tras commit). */
    private function sendTimbradaMail(CfdiInvoice $invoice): void
    {
        DB::afterCommit(function () use ($invoice) {
            try {
                Mail::to($invoice->receptor_email)->send(new CfdiTimbradaMail($invoice));
            } catch (\Throwable $e) {
                // El timbrado ya es válido; el correo se puede reenviar
                // descargando XML/PDF. No se pierde la factura por SMTP.
                Log::warning('CFDI timbrada sin envío de correo', [
                    'cfdi_invoice_id' => $invoice->id, 'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * Claves SAT de los conceptos: formato válido siempre (una clave
     * mal formada genera un XML que ningún PAC acepta) y, con PAC
     * real, sin la genérica 01010101. En modo simulado la genérica no
     * bloquea, para probar el flujo sin claves todavía. La global usa
     * 01010101 por diseño (un concepto por remisión).
     */
    private function assertSatClaves(CfdiInvoice $invoice): void
    {
        $items = $invoice->items()->get();
        foreach ($items as $item) {
            if (! preg_match('/^\d{8}$/', (string) $item->clave_prod_serv)
                || ! preg_match('/^[A-Z0-9]{2,3}$/', strtoupper((string) $item->clave_unidad))
                || ! in_array($item->objeto_imp, ['01', '02', '03', '04'], true)) {
                throw ValidationException::withMessages([
                    'clave_sat' => "Claves SAT inválidas en «{$item->descripcion}» (producto/servicio 8 dígitos, unidad 2-3 caracteres, objeto de impuesto 01-04). Corrígelas en el producto (Facturación CFDI).",
                ]);
            }
            if ($item->objeto_imp === '02'
                && ! in_array(round((float) $item->tax_rate, 4), [0.0, 0.08, 0.16], true)) {
                throw ValidationException::withMessages([
                    'clave_sat' => "La tasa de IVA de «{$item->descripcion}» no es una tasa SAT válida (0%, 8% o 16%).",
                ]);
            }
        }
        if ($invoice->es_global || $this->pac->driverName() === 'simulado') {
            return;
        }
        $genericos = $items
            ->where('clave_prod_serv', '01010101')
            ->pluck('descripcion')
            ->unique()
            ->all();
        if ($genericos) {
            throw ValidationException::withMessages([
                'clave_sat' => 'Falta la clave SAT real de: '.implode(', ', $genericos).'. Ponla en el producto (Facturación CFDI) antes de timbrar.',
            ]);
        }
    }

    /**
     * Autofactura pública: el cliente factura su remisión con
     * folio + total. $data: folio_ticket, total, rfc, nombre,
     * regimen, cp, uso_cfdi, email?
     */
    public function autofactura(array $data): CfdiInvoice
    {
        $transaction = Transaction::where('invoice', trim((string) $data['folio_ticket']))->first();
        if (! $transaction || abs((float) $transaction->grand_total - (float) $data['total']) > 0.01) {
            throw ValidationException::withMessages(['folio_ticket' => 'No encontramos una remisión con ese folio y total. Revisa los datos de tu ticket.']);
        }
        // El plazo corre desde el cobro (paid_at), no desde que se creó
        // la venta a crédito.
        $cobradaEl = $transaction->paid_at ?? $transaction->created_at;
        if ($cobradaEl && Carbon::parse($cobradaEl)->lt(now()->subDays((int) config('cfdi.autofactura_dias')))) {
            throw ValidationException::withMessages(['folio_ticket' => 'El plazo para autofacturar esta remisión ya venció.']);
        }

        return $this->createFromTransaction($transaction, $data);
    }

    public function assertTransactionInvoiceable(Transaction $transaction): void
    {
        if ((string) $transaction->payment_status?->value !== 'paid' && $transaction->payment_status !== 'paid') {
            throw ValidationException::withMessages(['venta' => 'Solo se factura una remisión pagada.']);
        }
        $existing = CfdiInvoice::where('transaction_id', $transaction->id)
            ->where('status', '!=', 'cancelada')->exists();
        if ($existing) {
            throw ValidationException::withMessages(['venta' => 'Esta remisión ya tiene factura CFDI.']);
        }
        if ((float) $transaction->grand_total <= 0) {
            throw ValidationException::withMessages(['venta' => 'Una remisión en $0 no se factura.']);
        }
        $inGlobal = DB::table('cfdi_global_tickets')->where('transaction_id', $transaction->id)->exists();
        if ($inGlobal) {
            throw ValidationException::withMessages([
                'venta' => 'Esta remisión ya entró en una factura global; para facturarla individual hay que cancelar la global (motivo 04).',
            ]);
        }
    }

    /** Normaliza datos del receptor tal como van al XML. */
    public function normalizeReceptor(array $receptor): array
    {
        $receptor['rfc'] = strtoupper(trim((string) ($receptor['rfc'] ?? '')));
        $receptor['nombre'] = preg_replace('/\s+/', ' ', trim((string) ($receptor['nombre'] ?? '')));
        $receptor['regimen'] = trim((string) ($receptor['regimen'] ?? ''));
        $receptor['cp'] = trim((string) ($receptor['cp'] ?? ''));
        $receptor['uso_cfdi'] = strtoupper(trim((string) ($receptor['uso_cfdi'] ?? 'G03'))) ?: 'G03';
        $email = trim((string) ($receptor['email'] ?? ''));
        $receptor['email'] = $email !== '' ? $email : null;

        return $receptor;
    }

    public function validateReceptor(array $receptor): void
    {
        $receptor = $this->normalizeReceptor($receptor);
        $errors = [];
        if (! CfdiCatalogs::rfcValido($receptor['rfc'])) {
            $errors['rfc'] = 'RFC no válido.';
        }
        if ($receptor['nombre'] === '') {
            $errors['nombre'] = 'La razón social / nombre es obligatoria (como en la constancia).';
        }
        if (! array_key_exists($receptor['regimen'], CfdiCatalogs::REGIMENES)) {
            $errors['regimen'] = 'Régimen fiscal no válido.';
        } elseif (! isset($errors['rfc'])
            && ! CfdiCatalogs::regimenCorrespondeARfc($receptor['regimen'], $receptor['rfc'])) {
            $errors['regimen'] = 'El régimen fiscal no corresponde al tipo de persona del RFC (moral/física).';
        }
        if (! preg_match('/^\d{5}$/', $receptor['cp'])) {
            $errors['cp'] = 'Código postal fiscal de 5 dígitos.';
        }
        $uso = $receptor['uso_cfdi'];
        if (! array_key_exists($uso, CfdiCatalogs::USOS_CFDI) || $uso === 'CP01') {
            $errors['uso_cfdi'] = 'Uso de CFDI no válido para ingreso.';
        }
        // Reglas SAT que el PAC rechaza si no se cumplen:
        if (CfdiCatalogs::esRfcGenerico($receptor['rfc'])) {
            if ($receptor['regimen'] !== '616') {
                $errors['regimen'] = 'Con RFC genérico el régimen debe ser 616 (Sin obligaciones fiscales).';
            }
            if ($uso !== 'S01') {
                $errors['uso_cfdi'] = 'Con RFC genérico el uso de CFDI debe ser S01 (Sin efectos fiscales).';
            }
        } elseif ($receptor['regimen'] === '616' && $uso !== 'S01') {
            $errors['uso_cfdi'] = 'Con régimen 616 el uso de CFDI debe ser S01 (Sin efectos fiscales).';
        }
        if (mb_strlen($receptor['rfc']) === 12 && str_starts_with($uso, 'D')) {
            $errors['uso_cfdi'] = 'Los usos D (deducciones personales) son solo para personas físicas.';
        }
        if (!in_array($uso, self::class ? \App\Support\CfdiCatalogs::USO_POR_REGIMEN[$receptor['regimen']] ?? [] : [], true) && $uso !== 'CP01') {
            $errors['uso_cfdi'] = 'Uso de CFDI no disponible para el régimen seleccionado.';
        }
        if ($receptor['email'] !== null && ! filter_var($receptor['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Correo de facturación no válido.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array{0:string,1:string} [metodo_pago, forma_pago] */
    private function validateMetodoFormaPago(?string $metodo, ?string $forma, Transaction $transaction): array
    {
        $metodo = strtoupper(trim((string) ($metodo ?: 'PUE')));
        if (! array_key_exists($metodo, CfdiCatalogs::METODOS_PAGO)) {
            throw ValidationException::withMessages(['metodo_pago' => 'Método de pago no válido (PUE o PPD).']);
        }
        if ($metodo === 'PPD') {
            // En PPD la forma de pago siempre es 99 Por definir.
            return [$metodo, '99'];
        }
        $forma = $this->formaPagoMayorMonto(collect([$transaction])); // pago ticket manda; captura manual ignorada
        if (! array_key_exists($forma, CfdiCatalogs::FORMAS_PAGO) || $forma === '99') {
            throw ValidationException::withMessages([
                'forma_pago' => 'Forma de pago no válida para PUE (99 Por definir es solo para PPD).',
            ]);
        }

        return [$metodo, $forma];
    }

    private function assertCalculoValido(array $calc, float $totalCobrado): void
    {
        if (empty($calc['items'])) {
            throw ValidationException::withMessages(['venta' => 'La remisión no tiene partidas para facturar.']);
        }
        foreach ($calc['items'] as $item) {
            if ((float) $item['importe'] < 0 || (float) $item['tax_importe'] < 0) {
                throw ValidationException::withMessages([
                    'venta' => 'El descuento deja un concepto en negativo; revisa la remisión antes de facturar.',
                ]);
            }
        }
        if (abs((float) $calc['total'] - round($totalCobrado, 2)) > 0.01) {
            throw ValidationException::withMessages([
                'venta' => 'El total fiscal no cuadra con el total cobrado de la remisión.',
            ]);
        }
    }

    /**
     * Rango y nodo Meses de la global según periodicidad SAT:
     * bimestral usa 13-18, el resto el mes 01-12.
     *
     * @return array{0:string,1:string,2:string} [desde, hasta, meses]
     */
    private function globalPeriod(Carbon $date, string $periodicidad): array
    {
        switch ($periodicidad) {
            case '02': // Semanal: lunes a domingo de esa semana
                $desde = $date->copy()->startOfWeek(Carbon::MONDAY);
                $hasta = $desde->copy()->addDays(6);
                break;
            case '03': // Quincenal
                $desde = $date->copy()->day($date->day <= 15 ? 1 : 16);
                $hasta = $date->day <= 15
                    ? $date->copy()->day(15)
                    : $date->copy()->endOfMonth();
                break;
            case '04': // Mensual
                $desde = $date->copy()->startOfMonth();
                $hasta = $date->copy()->endOfMonth();
                break;
            case '05': // Bimestral: ene-feb, mar-abr, ...
                $mesInicio = $date->month % 2 === 1 ? $date->month : $date->month - 1;
                $desde = $date->copy()->month($mesInicio)->startOfMonth();
                $hasta = $desde->copy()->addMonth()->endOfMonth();
                $meses = (string) (12 + intdiv($mesInicio + 1, 2));

                return [$desde->toDateString(), $hasta->toDateString(), $meses];
            default: // 01 Diario
                $desde = $hasta = $date;
        }

        return [$desde->toDateString(), $hasta->toDateString(), $date->format('m')];
    }

    private function formaPagoMayorMonto($tickets): string
    {
        $porForma = [];
        foreach ($tickets as $ticket) {
            $tenders = $ticket->relationLoaded('tenders') ? $ticket->tenders : $ticket->tenders()->get();
            if ($tenders->isNotEmpty()) {
                foreach ($tenders as $t) {
                    $forma = CfdiCatalogs::formaPagoDesdePos($t->method ?? $t->payment_method ?? null);
                    if ($forma !== '99') $porForma[$forma] = ($porForma[$forma] ?? 0) + (float) $t->amount;
                }
                continue;
            }
            $forma = CfdiCatalogs::formaPagoDesdePos($ticket->payment_method);
            if ($forma === '99') $forma = '01';
            $porForma[$forma] = ($porForma[$forma] ?? 0) + (float) $ticket->grand_total;
        }
        // desempate fijo auditado: menor clave SAT entre máximos
        if ($porForma) { $max=max($porForma); $c=array_keys(array_filter($porForma,fn($v)=>abs($v-$max)<0.005)); sort($c); return (string)$c[0]; }
        arsort($porForma);

        return (string) (array_key_first($porForma) ?: '01');
    }

    private function saveCustomerFiscalData(Transaction $transaction, array $receptor): void
    {
        if (! $transaction->customer_id || CfdiCatalogs::esRfcGenerico($receptor['rfc'])) {
            return;
        }
        $customer = Customer::find($transaction->customer_id);
        // Nunca pisar el cliente genérico "Venta a Público" con los
        // datos fiscales de quien autofacturó su remisión.
        if (! $customer || $customer->isVentaPublico()) {
            return;
        }
        $data = [
            'rfc' => $receptor['rfc'],
            'razon_social' => $receptor['nombre'],
            'regimen_fiscal' => $receptor['regimen'],
            'uso_cfdi' => $receptor['uso_cfdi'],
            'codigo_postal_fiscal' => $receptor['cp'],
        ];
        if (! empty($receptor['email'])) {
            $data['email_facturacion'] = $receptor['email'];
        }
        $customer->update($data);
    }
}
