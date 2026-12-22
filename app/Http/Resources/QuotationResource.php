<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class QuotationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'folio' => $this->folio,
            'status' => $this->status,
            'effective_status' => $this->effective_status,
            'customer_id' => $this->customer_id !== null ? (int) $this->customer_id : null,
            'customer' => $this->whenLoaded('customer', fn () => $this->customer ? [
                'id' => $this->customer->id,
                'name' => $this->customer->name,
                'rfc' => $this->customer->rfc,
            ] : null),
            'warehouse_id' => $this->warehouse_id !== null ? (int) $this->warehouse_id : null,
            'price_list_id' => $this->price_list_id !== null ? (int) $this->price_list_id : null,
            'created_by' => $this->created_by !== null ? (int) $this->created_by : null,
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ] : null),
            'converted_transaction_id' => $this->converted_transaction_id !== null ? (int) $this->converted_transaction_id : null,
            'valid_until' => optional($this->valid_until)->toDateString(),
            'subtotal' => (int) $this->subtotal,
            'tax_total' => (int) $this->tax_total,
            'discount' => (int) $this->discount,
            'total' => (int) $this->total,
            'note' => $this->note,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id !== null ? (int) $item->product_id : null,
                'description' => $item->description,
                'qty' => (int) $item->qty,
                'unit_price' => (int) $item->unit_price,
                'tax_rate' => (float) $item->tax_rate,
                'line_total' => (int) $item->line_total,
            ])->values()),
            'created_at' => optional($this->created_at)->toISOString(),
            'updated_at' => optional($this->updated_at)->toISOString(),
        ];
    }
}
