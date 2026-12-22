<?php

namespace App\Http\Resources;

use App\Services\ModifierService;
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
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier ? [
                'id' => $this->supplier->id,
                'name' => $this->supplier->name,
            ] : null),
            'buy_price' => (float) $this->buy_price,
            'sell_price' => (float) $this->sell_price,
            'stock' => (int) $this->stock,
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
            'modifier_groups' => $this->whenLoaded('modifierGroups', fn () => app(ModifierService::class)
                ->attachableGroups($this->resource)
                ->map(fn ($group) => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'selection_type' => $group->selection_type,
                    'min_select' => (int) $group->min_select,
                    'max_select' => $group->max_select !== null ? (int) $group->max_select : null,
                    'options' => $group->modifiers->map(fn ($modifier) => [
                        'id' => $modifier->id,
                        'name' => $modifier->name,
                        'price_delta' => (int) $modifier->effective_price_delta,
                        'is_default' => (bool) $modifier->is_default,
                    ])->values(),
                ])->values()),
            'created_at' => optional($this->created_at)->toISOString(),
            'updated_at' => optional($this->updated_at)->toISOString(),
        ];
    }
}
