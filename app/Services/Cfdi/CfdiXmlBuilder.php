<?php

namespace App\Services\Cfdi;

use App\Models\CfdiInvoice;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\DB;

/**
 * Genera el XML CFDI 4.0 (ingreso, global y complemento de pago).
 * Es el XML SIN timbrar: no lleva Sello/Certificado/NoCertificado,
 * eso lo agrega el PAC al timbrar. Sin PAC queda como borrador fiscal.
 */
class CfdiXmlBuilder
{
    private const NS_CFDI = 'http://www.sat.gob.mx/cfd/4';

    private const NS_PAGO = 'http://www.sat.gob.mx/Pagos20';

    private function money(float|string $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    public function build(CfdiInvoice $invoice): string
    {
        $invoice->loadMissing(['items', 'payments.documents']);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $root = $dom->createElementNS(self::NS_CFDI, 'cfdi:Comprobante');
        $dom->appendChild($root);
        $root->setAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $schema = 'http://www.sat.gob.mx/cfd/4 http://www.sat.gob.mx/sitio_internet/cfd/4/cfdv40.xsd';
        if ($invoice->tipo === 'P') {
            $root->setAttribute('xmlns:pago20', self::NS_PAGO);
            $schema .= ' http://www.sat.gob.mx/Pagos20 http://www.sat.gob.mx/sitio_internet/cfd/Pagos/Pagos20.xsd';
        }
        $root->setAttribute('xsi:schemaLocation', $schema);
        $root->setAttribute('Version', '4.0');
        if ($invoice->serie) {
            $root->setAttribute('Serie', $invoice->serie);
        }
        $root->setAttribute('Folio', (string) $invoice->folio);
        $root->setAttribute('Fecha', $invoice->fecha->format('Y-m-d\TH:i:s'));
        if ($invoice->tipo !== 'P') {
            $root->setAttribute('FormaPago', $invoice->metodo_pago === 'PPD' ? '99' : ($invoice->forma_pago ?: '99'));
        }
        $root->setAttribute('SubTotal', $this->money($invoice->subtotal));
        if ((float) $invoice->descuento > 0) {
            $root->setAttribute('Descuento', $this->money($invoice->descuento));
        }
        $root->setAttribute('Moneda', $invoice->moneda ?: 'MXN');
        $root->setAttribute('Total', $this->money($invoice->total));
        $root->setAttribute('TipoDeComprobante', $invoice->tipo);
        if ($invoice->tipo !== 'P') {
            $root->setAttribute('MetodoPago', $invoice->metodo_pago ?: 'PUE');
        }
        $root->setAttribute('LugarExpedicion', $invoice->lugar_expedicion);
        $root->setAttribute('Exportacion', '01');

        if ($invoice->es_global) {
            $global = $dom->createElementNS(self::NS_CFDI, 'cfdi:InformacionGlobal');
            $global->setAttribute('Periodicidad', $invoice->global_periodicidad ?: '01');
            $global->setAttribute('Meses', $invoice->global_meses ?: $invoice->fecha->format('m'));
            $global->setAttribute('Año', (string) ($invoice->global_anio ?: $invoice->fecha->format('Y')));
            $root->appendChild($global);
        }

        $emisor = $dom->createElementNS(self::NS_CFDI, 'cfdi:Emisor');
        $emisor->setAttribute('Rfc', $invoice->emisor_rfc);
        $emisor->setAttribute('Nombre', $invoice->emisor_nombre);
        $emisor->setAttribute('RegimenFiscal', $invoice->emisor_regimen);
        $root->appendChild($emisor);

        $receptor = $dom->createElementNS(self::NS_CFDI, 'cfdi:Receptor');
        $receptor->setAttribute('Rfc', $invoice->receptor_rfc);
        $receptor->setAttribute('Nombre', $invoice->receptor_nombre);
        $receptor->setAttribute('DomicilioFiscalReceptor', $invoice->receptor_cp);
        $receptor->setAttribute('RegimenFiscalReceptor', $invoice->receptor_regimen);
        $receptor->setAttribute('UsoCFDI', $invoice->tipo === 'P' ? 'CP01' : $invoice->uso_cfdi);
        $root->appendChild($receptor);

        $conceptos = $dom->createElementNS(self::NS_CFDI, 'cfdi:Conceptos');
        $root->appendChild($conceptos);
        if ($invoice->tipo === 'P') {
            $c = $dom->createElementNS(self::NS_CFDI, 'cfdi:Concepto');
            $c->setAttribute('ClaveProdServ', '84111506');
            $c->setAttribute('Cantidad', '1');
            $c->setAttribute('ClaveUnidad', 'ACT');
            $c->setAttribute('Descripcion', 'Pago');
            $c->setAttribute('ValorUnitario', '0');
            $c->setAttribute('Importe', '0');
            $c->setAttribute('ObjetoImp', '01');
            $conceptos->appendChild($c);
        } else {
            foreach ($invoice->items as $item) {
                $conceptos->appendChild($this->concepto($dom, $item));
            }
            $traslados = CfdiCalculator::trasladosPorTasa(
                $invoice->items->map(fn ($i) => $i->toArray())->all()
            );
            if ($traslados) {
                $impuestos = $dom->createElementNS(self::NS_CFDI, 'cfdi:Impuestos');
                $impuestos->setAttribute('TotalImpuestosTrasladados', $this->money($invoice->total_impuestos_trasladados));
                $trasladosNode = $dom->createElementNS(self::NS_CFDI, 'cfdi:Traslados');
                foreach ($traslados as $t) {
                    $trasladosNode->appendChild($this->traslado($dom, $t['base'], $t['tasa'], $t['importe']));
                }
                $impuestos->appendChild($trasladosNode);
                $root->appendChild($impuestos);
            }
        }

        if ($invoice->tipo === 'P') {
            $root->appendChild($this->complementoPago($dom, $invoice));
        }

        return $dom->saveXML();
    }

    private function concepto(DOMDocument $dom, $item): DOMElement
    {
        $c = $dom->createElementNS(self::NS_CFDI, 'cfdi:Concepto');
        $c->setAttribute('ClaveProdServ', $item->clave_prod_serv);
        $c->setAttribute('Cantidad', rtrim(rtrim(number_format((float) $item->cantidad, 4, '.', ''), '0'), '.'));
        $c->setAttribute('ClaveUnidad', $item->clave_unidad);
        $c->setAttribute('Descripcion', $item->descripcion);
        $c->setAttribute('ValorUnitario', number_format((float) $item->valor_unitario, 6, '.', ''));
        $c->setAttribute('Importe', $this->money($item->importe));
        if ((float) $item->descuento > 0) {
            $c->setAttribute('Descuento', $this->money($item->descuento));
        }
        $c->setAttribute('ObjetoImp', $item->objeto_imp);
        // Solo 02 desglosa; 01/03/04 van sin nodo de impuestos.
        if ($item->objeto_imp === '02') {
            $impuestos = $dom->createElementNS(self::NS_CFDI, 'cfdi:Impuestos');
            $traslados = $dom->createElementNS(self::NS_CFDI, 'cfdi:Traslados');
            $traslados->appendChild($this->traslado($dom, (float) $item->tax_base, (float) $item->tax_rate, (float) $item->tax_importe));
            $impuestos->appendChild($traslados);
            $c->appendChild($impuestos);
        }

        return $c;
    }

    private function traslado(DOMDocument $dom, float $base, float $tasa, float $importe): DOMElement
    {
        $t = $dom->createElementNS(self::NS_CFDI, 'cfdi:Traslado');
        $t->setAttribute('Base', $this->money($base));
        $t->setAttribute('Impuesto', '002'); // IVA
        $t->setAttribute('TipoFactor', 'Tasa');
        $t->setAttribute('TasaOCuota', number_format($tasa, 6, '.', ''));
        $t->setAttribute('Importe', $this->money($importe));

        return $t;
    }

    private function complementoPago(DOMDocument $dom, CfdiInvoice $invoice): DOMElement
    {
        $complemento = $dom->createElementNS(self::NS_CFDI, 'cfdi:Complemento');
        $pagos = $dom->createElementNS(self::NS_PAGO, 'pago20:Pagos');
        $pagos->setAttribute('Version', '2.0');

        $totalPagos = 0.0;
        $totalesTraslados = [];
        foreach ($invoice->payments as $payment) {
            $totalPagos += (float) $payment->monto;
            $pago = $dom->createElementNS(self::NS_PAGO, 'pago20:Pago');
            $pago->setAttribute('FechaPago', $payment->fecha_pago->format('Y-m-d\TH:i:s'));
            $pago->setAttribute('FormaDePagoP', $payment->forma_pago);
            $pago->setAttribute('MonedaP', $payment->moneda ?: 'MXN');
            $pago->setAttribute('Monto', $this->money($payment->monto));
            if ($payment->num_operacion) {
                $pago->setAttribute('NumOperacion', $payment->num_operacion);
            }
            foreach ($payment->documents as $doc) {
                $dr = $dom->createElementNS(self::NS_PAGO, 'pago20:DoctoRelacionado');
                $dr->setAttribute('IdDocumento', $doc->uuid_documento ?: 'PENDIENTE-DE-TIMBRAR');
                if ($doc->serie) {
                    $dr->setAttribute('Serie', $doc->serie);
                }
                if ($doc->folio) {
                    $dr->setAttribute('Folio', (string) $doc->folio);
                }
                $dr->setAttribute('MonedaDR', $doc->moneda ?: 'MXN');
                $dr->setAttribute('EquivalenciaDR', '1');
                $dr->setAttribute('NumParcialidad', (string) $doc->num_parcialidad);
                $dr->setAttribute('ImpSaldoAnt', $this->money($doc->imp_saldo_ant));
                $dr->setAttribute('ImpPagado', $this->money($doc->imp_pagado));
                $dr->setAttribute('ImpSaldoInsoluto', $this->money($doc->imp_saldo_insoluto));
                $dr->setAttribute('ObjetoImpDR', $doc->objeto_imp);
                if ($doc->objeto_imp === '02') {
                    // Un TrasladoDR por tasa (16% y 0% separados); documentos
                    // viejos sin desglose caen al traslado único guardado.
                    $docTaxes = DB::table('cfdi_payment_document_taxes')
                        ->where('cfdi_payment_document_id', $doc->id)
                        ->orderByDesc('tax_rate')
                        ->get();
                    if ($docTaxes->isEmpty()) {
                        $docTaxes = collect([(object) [
                            'tax_rate' => $doc->tax_rate, 'tax_base' => $doc->tax_base, 'tax_importe' => $doc->tax_importe,
                        ]]);
                    }
                    $impuestos = $dom->createElementNS(self::NS_PAGO, 'pago20:ImpuestosDR');
                    $traslados = $dom->createElementNS(self::NS_PAGO, 'pago20:TrasladosDR');
                    foreach ($docTaxes as $docTax) {
                        $t = $dom->createElementNS(self::NS_PAGO, 'pago20:TrasladoDR');
                        $t->setAttribute('BaseDR', $this->money($docTax->tax_base));
                        $t->setAttribute('ImpuestoDR', '002');
                        $t->setAttribute('TipoFactorDR', 'Tasa');
                        $t->setAttribute('TasaOCuotaDR', number_format((float) $docTax->tax_rate, 6, '.', ''));
                        $t->setAttribute('ImporteDR', $this->money($docTax->tax_importe));
                        $traslados->appendChild($t);
                        $key = number_format((float) $docTax->tax_rate, 6, '.', '');
                        $totalesTraslados[$key] ??= ['base' => 0.0, 'importe' => 0.0];
                        $totalesTraslados[$key]['base'] += (float) $docTax->tax_base;
                        $totalesTraslados[$key]['importe'] += (float) $docTax->tax_importe;
                    }
                    $impuestos->appendChild($traslados);
                    $dr->appendChild($impuestos);
                }
                $pago->appendChild($dr);
            }
            $pagos->appendChild($pago);
        }

        $totales = $dom->createElementNS(self::NS_PAGO, 'pago20:Totales');
        foreach ($totalesTraslados as $tasa => $t) {
            $suffix = match ($tasa) {
                '0.160000' => 'IVA16', '0.080000' => 'IVA8', '0.000000' => 'IVA0', default => null
            };
            if ($suffix) {
                $totales->setAttribute("TotalTrasladosBase{$suffix}", $this->money($t['base']));
                $totales->setAttribute("TotalTrasladosImpuesto{$suffix}", $this->money($t['importe']));
            }
        }
        $totales->setAttribute('MontoTotalPagos', $this->money($totalPagos));
        $pagos->insertBefore($totales, $pagos->firstChild);
        $complemento->appendChild($pagos);

        return $complemento;
    }
}
