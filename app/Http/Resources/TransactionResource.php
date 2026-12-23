<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice' => $this->invoice,
            'cashier' => $this->whenLoaded('cashier', fn () => [
                'id' => $this->cashier->id,
                'name' => $this->cashier->name,
            ]),
            'customer' => $this->whenLoaded('customer', fn () => [
                'id' => $this->customer->id,
                'name' => $this->customer->name,
                'phone' => $this->customer->phone,
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn () => [
                'id' => $this->warehouse->id,
                'name' => $this->warehouse->name,
            ]),
            'cash_register_id' => $this->cash_register_id ? (int) $this->cash_register_id : null,
            'cash_register' => $this->whenLoaded('cashRegister', fn () => $this->cashRegister ? [
                'id' => $this->cashRegister->id,
                'code' => $this->cashRegister->code,
                'name' => $this->cashRegister->name,
                'paper_size' => (int) $this->cashRegister->paper_size,
            ] : null),
            'subtotal' => (float) $this->subtotal,
            'discount' => (float) $this->discount,
            'shipping_cost' => (float) $this->shipping_cost,
            'tax_rate' => (float) $this->tax_rate,
            'tax_total' => (float) $this->tax_total,
            'loyalty_discount_total' => (float) $this->loyalty_discount_total,
            'customer_voucher_discount' => (float) $this->customer_voucher_discount,
            'grand_total' => (float) $this->grand_total,
            'cash' => (float) $this->cash,
            'change' => (float) $this->change,
            'payment_method' => $this->payment_method,
            'payment_status' => $this->payment_status?->value,
            'payment_reference' => $this->payment_reference,
            'payment_url' => $this->payment_url,
            'qr_string' => $this->qr_string,
            'tenders' => $this->whenLoaded('tenders', fn () => TransactionTenderResource::collection($this->tenders)),
            'discount_reason' => $this->discount_reason,
            'discount_approval_status' => $this->discount_approval_status,
            'salesperson_id' => $this->salesperson_id !== null ? (int) $this->salesperson_id : null,
            'commission_rate' => $this->commission_rate !== null ? (float) $this->commission_rate : null,
            'commission_amount' => $this->commission_amount !== null ? (float) $this->commission_amount : null,
            'commission_is_shared' => (bool) $this->commission_is_shared,
            // Datos de entrega (envío local/paquetería)
            'delivery' => [
                'delivery_type' => $this->delivery_type,
                'courier' => $this->courier,
                'recipient_name' => $this->recipient_name,
                'recipient_phone' => $this->recipient_phone,
                'delivery_street' => $this->delivery_street,
                'delivery_colonia' => $this->delivery_colonia,
                'delivery_municipio' => $this->delivery_municipio,
                'delivery_estado' => $this->delivery_estado,
                'delivery_cp' => $this->delivery_cp,
                'tracking_number' => $this->tracking_number,
                'delivery_shipping_cost' => (int) ($this->delivery_shipping_cost ?? 0),
                'shipping_included_in_total' => (bool) ($this->shipping_included_in_total ?? false),
            ],
            'created_at' => optional($this->created_at)->toISOString(),
            'details' => $this->whenLoaded('details', fn () => $this->details->map(fn ($d) => [
                'id' => $d->id,
                'product_id' => $d->product_id,
                'product_name' => $d->product?->title,
                'qty' => (float) $d->qty,
                'unit_price' => (float) $d->unit_price,
                'price' => (float) $d->price,
                'discount_total' => (float) $d->discount_total,
            ])),
        ];
    }
}
