<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * CFDI sin el XML en el cuerpo (se descarga en /cfdi/{id}/xml);
 * solo se indica si existe y si ya está timbrado.
 */
class CfdiInvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tipo' => $this->tipo,
            'es_global' => (bool) $this->es_global,
            'serie' => $this->serie,
            'folio' => $this->folio,
            'fecha' => optional($this->fecha)->toISOString(),
            'status' => $this->status,
            'uuid' => $this->uuid,
            'transaction_id' => $this->transaction_id !== null ? (int) $this->transaction_id : null,
            'transaction' => $this->whenLoaded('transaction', fn () => $this->transaction ? [
                'id' => $this->transaction->id,
                // Campo interno `invoice` = folio de la remisión.
                'documento' => 'remision',
                'invoice' => $this->transaction->invoice,
                'grand_total' => (int) $this->transaction->grand_total,
            ] : null),
            'customer_id' => $this->customer_id !== null ? (int) $this->customer_id : null,
            'customer' => $this->whenLoaded('customer', fn () => $this->customer ? [
                'id' => $this->customer->id,
                'name' => $this->customer->name,
            ] : null),
            'warehouse_id' => $this->warehouse_id !== null ? (int) $this->warehouse_id : null,
            'emisor' => [
                'rfc' => $this->emisor_rfc,
                'nombre' => $this->emisor_nombre,
                'regimen' => $this->emisor_regimen,
                'lugar_expedicion' => $this->lugar_expedicion,
            ],
            'receptor' => [
                'rfc' => $this->receptor_rfc,
                'nombre' => $this->receptor_nombre,
                'regimen' => $this->receptor_regimen,
                'cp' => $this->receptor_cp,
                'email' => $this->receptor_email,
                'uso_cfdi' => $this->uso_cfdi,
            ],
            'metodo_pago' => $this->metodo_pago,
            'forma_pago' => $this->forma_pago,
            'moneda' => $this->moneda,
            'subtotal' => (float) $this->subtotal,
            'descuento' => (float) $this->descuento,
            'total_impuestos_trasladados' => (float) $this->total_impuestos_trasladados,
            'total' => (float) $this->total,
            'global' => $this->es_global ? [
                'periodicidad' => $this->global_periodicidad,
                'meses' => $this->global_meses,
                'anio' => $this->global_anio !== null ? (int) $this->global_anio : null,
            ] : null,
            'pac_driver' => $this->pac_driver,
            'pac_error' => $this->pac_error,
            'has_xml' => ! empty($this->xml) || ! empty($this->xml_timbrado),
            'xml_timbrado' => ! empty($this->xml_timbrado),
            'cancel_motivo' => $this->cancel_motivo,
            'cancel_folio_sustitucion' => $this->cancel_folio_sustitucion,
            'cancelled_at' => optional($this->cancelled_at)->toISOString(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'clave_prod_serv' => $item->clave_prod_serv,
                'cantidad' => (float) $item->cantidad,
                'clave_unidad' => $item->clave_unidad,
                'descripcion' => $item->descripcion,
                'valor_unitario' => (float) $item->valor_unitario,
                'importe' => (float) $item->importe,
                'descuento' => (float) $item->descuento,
                'objeto_imp' => $item->objeto_imp,
                'tax_rate' => (float) $item->tax_rate,
                'tax_base' => (float) $item->tax_base,
                'tax_importe' => (float) $item->tax_importe,
            ])->values()),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn ($payment) => [
                'id' => $payment->id,
                'fecha_pago' => optional($payment->fecha_pago)->toISOString(),
                'forma_pago' => $payment->forma_pago,
                'moneda' => $payment->moneda,
                'monto' => (float) $payment->monto,
                'num_operacion' => $payment->num_operacion,
                'documents' => $payment->relationLoaded('documents')
                    ? $payment->documents->map(fn ($doc) => [
                        'id' => $doc->id,
                        'related_invoice_id' => $doc->related_invoice_id !== null ? (int) $doc->related_invoice_id : null,
                        'uuid_documento' => $doc->uuid_documento,
                        'serie' => $doc->serie,
                        'folio' => $doc->folio,
                        'num_parcialidad' => (int) $doc->num_parcialidad,
                        'imp_saldo_ant' => (float) $doc->imp_saldo_ant,
                        'imp_pagado' => (float) $doc->imp_pagado,
                        'imp_saldo_insoluto' => (float) $doc->imp_saldo_insoluto,
                    ])->values()
                    : [],
            ])->values()),
            'created_at' => optional($this->created_at)->toISOString(),
            'updated_at' => optional($this->updated_at)->toISOString(),
        ];
    }
}
