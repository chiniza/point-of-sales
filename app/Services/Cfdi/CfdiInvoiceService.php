<?php

namespace App\Services\Cfdi;

use App\Models\CfdiInvoice;
use App\Models\Customer;
use App\Models\Transaction;
use App\Services\Cfdi\Pac\PacManager;
use App\Support\CfdiCatalogs;
use Illuminate\Support\Facades\DB;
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
        if (empty($emisor['rfc'])) {
            throw ValidationException::withMessages([
                'emisor' => 'Falta configurar el RFC del emisor (CFDI_EMISOR_RFC en el entorno).',
            ]);
        }

        return [
            'emisor_rfc' => strtoupper($emisor['rfc']),
            'emisor_nombre' => $emisor['nombre'],
            'emisor_regimen' => $emisor['regimen'],
            'lugar_expedicion' => $emisor['lugar_expedicion'],
        ];
    }

    private function nextFolio(string $serie): string
    {
        $max = CfdiInvoice::where('serie', $serie)->max('folio');

        return (string) (((int) $max) + 1);
    }

    /** Factura individual de una venta. $receptor: rfc, nombre, regimen, cp, uso_cfdi. */
    public function createFromTransaction(Transaction $transaction, array $receptor, array $options = []): CfdiInvoice
    {
        $this->assertTransactionInvoiceable($transaction);
        $this->validateReceptor($receptor);

        return DB::transaction(function () use ($transaction, $receptor, $options) {
            $calc = $this->calculator->fromTransaction($transaction);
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
                'receptor_rfc' => strtoupper($receptor['rfc']),
                'receptor_nombre' => $receptor['nombre'],
                'receptor_regimen' => $receptor['regimen'],
                'receptor_cp' => $receptor['cp'],
                'uso_cfdi' => $receptor['uso_cfdi'] ?? 'G03',
                'metodo_pago' => $options['metodo_pago'] ?? 'PUE',
                'forma_pago' => ($options['metodo_pago'] ?? 'PUE') === 'PPD'
                    ? '99'
                    : ($options['forma_pago'] ?? CfdiCatalogs::formaPagoDesdePos($transaction->payment_method)),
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
     * Factura global del periodo: tickets pagados sin factura individual
     * ni global previa, a RFC genérico XAXX010101000, uso S01, régimen 616.
     */
    public function createGlobal(string $fecha, string $periodicidad = '01', ?int $warehouseId = null, ?int $createdBy = null): CfdiInvoice
    {
        $tickets = Transaction::query()
            ->whereDate('created_at', $fecha)
            ->where('payment_status', 'paid')
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->whereDoesntHave('cfdiInvoice', fn ($q) => $q->where('status', '!=', 'cancelada'))
            ->whereDoesntHave('cfdiGlobalInvoices')
            ->with('details.product')
            ->get();

        if ($tickets->isEmpty()) {
            throw ValidationException::withMessages([
                'fecha' => 'No hay tickets pagados sin facturar en esa fecha.',
            ]);
        }

        return DB::transaction(function () use ($tickets, $fecha, $periodicidad, $warehouseId, $createdBy) {
            // Un concepto por ticket (clave 01010101, IVA según el ticket):
            // se conserva el desglose 16%/0% sumando por tasa dentro del ticket.
            $lines = [];
            $grand = 0.0;
            foreach ($tickets as $ticket) {
                $calc = $this->calculator->fromTransaction($ticket);
                foreach (CfdiCalculator::trasladosPorTasa($calc['items']) as $t) {
                    $lines[] = [
                        'clave_prod_serv' => '01010101',
                        'cantidad' => 1,
                        'clave_unidad' => 'ACT',
                        'descripcion' => "Venta ticket {$ticket->invoice}",
                        'objeto_imp' => '02',
                        'tax_rate' => $t['tasa'],
                        'gross' => round($t['base'] + $t['importe'], 2),
                    ];
                }
                $grand += (float) $ticket->grand_total;
            }
            $calc = $this->calculator->calculate($lines, $grand);
            $serie = config('cfdi.serie_global', 'G');
            $date = \Carbon\Carbon::parse($fecha);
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
                'forma_pago' => '01',
                'moneda' => 'MXN',
                'subtotal' => $calc['subtotal'],
                'total_impuestos_trasladados' => $calc['impuestos'],
                'total' => $calc['total'],
                'global_periodicidad' => $periodicidad,
                'global_meses' => $date->format('m'),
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

    /** Complemento de pago (REP) para una factura PPD. */
    public function registerPayment(CfdiInvoice $related, array $data, ?int $createdBy = null): CfdiInvoice
    {
        if ($related->metodo_pago !== 'PPD') {
            throw ValidationException::withMessages([
                'factura' => 'El complemento de pago solo aplica a facturas PPD.',
            ]);
        }
        $monto = round((float) $data['monto'], 2);
        $pagadoPrevio = (float) DB::table('cfdi_payment_documents')
            ->where('related_invoice_id', $related->id)->sum('imp_pagado');
        $saldoAnt = round((float) $related->total - $pagadoPrevio, 2);
        if ($monto <= 0 || $monto > $saldoAnt + 0.01) {
            throw ValidationException::withMessages([
                'monto' => "El monto debe ser mayor a 0 y no pasar del saldo insoluto ({$saldoAnt}).",
            ]);
        }
        $parcialidad = DB::table('cfdi_payment_documents')
            ->where('related_invoice_id', $related->id)->count() + 1;
        // Desglose IVA del pago proporcional al de la factura.
        $ratio = (float) $related->total > 0 ? $monto / (float) $related->total : 0;
        $taxImporte = round((float) $related->total_impuestos_trasladados * $ratio, 2);
        $taxBase = round($monto - $taxImporte, 2);
        $taxRate = $taxBase > 0 ? round($taxImporte / $taxBase, 4) : 0.0;

        return DB::transaction(function () use ($related, $data, $monto, $saldoAnt, $parcialidad, $taxBase, $taxImporte, $taxRate, $createdBy) {
            $serie = config('cfdi.serie', 'A');
            $invoice = CfdiInvoice::create([
                ...$this->emisor(),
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
            $payment->documents()->create([
                'related_invoice_id' => $related->id,
                'uuid_documento' => $related->uuid,
                'serie' => $related->serie,
                'folio' => $related->folio,
                'moneda' => 'MXN',
                'num_parcialidad' => $parcialidad,
                'imp_saldo_ant' => $saldoAnt,
                'imp_pagado' => $monto,
                'imp_saldo_insoluto' => round($saldoAnt - $monto, 2),
                'objeto_imp' => '02',
                'tax_rate' => $taxRate,
                'tax_base' => $taxBase,
                'tax_importe' => $taxImporte,
            ]);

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
        if ($invoice->status === 'cancelada') {
            throw ValidationException::withMessages(['factura' => 'La factura ya está cancelada.']);
        }

        $result = $this->pac->driver()->cancel($invoice, $motivo, $folioSustitucion);
        if ($result['status'] !== 'cancelada') {
            $invoice->update(['pac_error' => $result['error'], 'pac_response' => $result['response']]);
            throw ValidationException::withMessages(['pac' => $result['error']]);
        }

        DB::transaction(function () use ($invoice, $motivo, $folioSustitucion, $result) {
            // Liberar tickets de la global para poder refacturarlos.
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
        $this->assertSatClavesReales($invoice);
        $xml = $this->xmlBuilder->build($invoice->fresh(['items', 'payments.documents']));
        $result = $this->pac->driver()->stamp($invoice, $xml);
        $invoice->update([
            'xml' => $xml,
            'status' => $result['status'],
            'uuid' => $result['uuid'],
            'xml_timbrado' => $result['xml_timbrado'],
            'pac_driver' => $this->pac->driverName(),
            'pac_response' => $result['response'],
            'pac_error' => $result['error'],
        ]);

        return $invoice->fresh(['items']);
    }

    /**
     * Con PAC real no se timbra con la clave genérica 01010101: avisa qué
     * productos necesitan su clave SAT. En modo simulado no bloquea, para
     * poder probar el flujo sin claves todavía. La factura global usa
     * 01010101 por diseño (un concepto por ticket) y no pasa por aquí.
     */
    private function assertSatClavesReales(CfdiInvoice $invoice): void
    {
        if ($invoice->es_global || config('cfdi.pac.driver', 'simulado') === 'simulado') {
            return;
        }
        $genericos = $invoice->items()
            ->where(function ($q) {
                $q->where('clave_prod_serv', '01010101')->orWhereNull('clave_prod_serv')->orWhere('clave_prod_serv', '');
            })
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
     * Autofactura pública: el cliente factura su ticket con folio + total.
     * $data: folio_ticket, total, rfc, nombre, regimen, cp, uso_cfdi, email?
     */
    public function autofactura(array $data): CfdiInvoice
    {
        $transaction = Transaction::where('invoice', trim($data['folio_ticket']))->first();
        if (! $transaction || abs((float) $transaction->grand_total - (float) $data['total']) > 0.01) {
            throw ValidationException::withMessages(['folio_ticket' => 'No encontramos un ticket con ese folio y total. Revisa los datos de tu ticket.']);
        }
        if ($transaction->created_at->lt(now()->subDays((int) config('cfdi.autofactura_dias')))) {
            throw ValidationException::withMessages(['folio_ticket' => 'El plazo para autofacturar este ticket ya venció.']);
        }

        return $this->createFromTransaction($transaction, $data);
    }

    public function assertTransactionInvoiceable(Transaction $transaction): void
    {
        if ((string) $transaction->payment_status?->value !== 'paid' && $transaction->payment_status !== 'paid') {
            throw ValidationException::withMessages(['venta' => 'Solo se factura una venta pagada.']);
        }
        $existing = CfdiInvoice::where('transaction_id', $transaction->id)
            ->where('status', '!=', 'cancelada')->exists();
        if ($existing) {
            throw ValidationException::withMessages(['venta' => 'Esta venta ya tiene factura.']);
        }
        $inGlobal = DB::table('cfdi_global_tickets')->where('transaction_id', $transaction->id)->exists();
        if ($inGlobal) {
            throw ValidationException::withMessages([
                'venta' => 'Este ticket ya entró en una factura global; para facturarlo individual hay que cancelar la global (motivo 04).',
            ]);
        }
    }

    public function validateReceptor(array $receptor): void
    {
        $errors = [];
        if (empty($receptor['rfc']) || ! CfdiCatalogs::rfcValido($receptor['rfc'])) {
            $errors['rfc'] = 'RFC no válido.';
        }
        if (empty($receptor['nombre'])) {
            $errors['nombre'] = 'La razón social / nombre es obligatoria (como en la constancia).';
        }
        if (empty($receptor['regimen']) || ! array_key_exists($receptor['regimen'], CfdiCatalogs::REGIMENES)) {
            $errors['regimen'] = 'Régimen fiscal no válido.';
        }
        if (empty($receptor['cp']) || ! preg_match('/^\d{5}$/', $receptor['cp'])) {
            $errors['cp'] = 'Código postal fiscal de 5 dígitos.';
        }
        $uso = $receptor['uso_cfdi'] ?? 'G03';
        if (! array_key_exists($uso, CfdiCatalogs::USOS_CFDI) || $uso === 'CP01') {
            $errors['uso_cfdi'] = 'Uso de CFDI no válido para ingreso.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function saveCustomerFiscalData(Transaction $transaction, array $receptor): void
    {
        if (! $transaction->customer_id) {
            return;
        }
        Customer::whereKey($transaction->customer_id)->update([
            'rfc' => strtoupper($receptor['rfc']),
            'razon_social' => $receptor['nombre'],
            'regimen_fiscal' => $receptor['regimen'],
            'uso_cfdi' => $receptor['uso_cfdi'] ?? 'G03',
            'codigo_postal_fiscal' => $receptor['cp'],
            'email_facturacion' => $receptor['email'] ?? null,
        ]);
    }
}
