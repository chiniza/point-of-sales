<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'barcode' => $this->barcode,
            'sku' => $this->sku,
            'image' => $this->image
                ? (str_starts_with($this->image, 'http') ? $this->image : url('storage/'.ltrim($this->image, '/')))
                : null,
            'category' => $this->whenLoaded('category', fn () => [
                'id' => $this->category->id,
                'name' => $this->category->name,
            ]),
            'supplier_id' => $this->supplier_id,
            'brand_id' => $this->brand_id,
            'brand' => $this->whenLoaded('brand', fn () => $this->brand ? [
                'id' => $this->brand->id,
                'name' => $this->brand->name,
            ] : null),
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier ? [
                'id' => $this->supplier->id,
                'name' => $this->supplier->name,
            ] : null),
            'buy_price' => (float) $this->buy_price,
            'sell_price' => (float) $this->sell_price,
            'stock' => (int) $this->stock,'warehouses'=>$this->whenLoaded('warehouses',fn()=> $this->warehouses->map(fn($w)=>['id'=>$w->id,'code'=>$w->code,'name'=>$w->name,'stock'=>(int)$w->pivot->stock])->values()),'is_active'=>(bool)($this->is_active??true),
            'min_stock' => (int) $this->min_stock,
            'max_stock' => (int) $this->max_stock,
            'tax_type' => $this->tax_type,
            'tax_rate' => (float) $this->tax_rate,
            'is_composite' => (bool) $this->is_composite,
            // Campos SAT (CFDI 4.0)
            'sat_clave_prod_serv' => $this->sat_clave_prod_serv,
            'sat_clave_unidad' => $this->sat_clave_unidad,
            'sat_objeto_imp' => $this->sat_objeto_imp,
            // Precios por lista: mapa {price_list_id: precio} + detalle con nombre.
            // (object) para que siempre sea mapa JSON {id: precio}, no lista reindexada.
            'price_list_prices' => $this->whenLoaded('priceListItems', fn () => (object) $this->priceListItems
                ->mapWithKeys(fn ($item) => [(string) $item->price_list_id => (int) $item->price])->all()),
            'price_lists' => $this->whenLoaded('priceListItems', fn () => $this->priceListItems->map(fn ($item) => [
                'price_list_id' => $item->price_list_id,
                'name' => $item->priceList?->name,
                'slug' => $item->priceList?->slug,
                'price' => (int) $item->price,
            ])->values()),
            'track_stock' => (bool) $this->tracksStock(),
            'created_at' => optional($this->created_at)->toISOString(),
            'updated_at' => optional($this->updated_at)->toISOString(),
        ];
    }
}
