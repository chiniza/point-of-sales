<?php

namespace App\Http\Requests\Product\Concerns;

use App\Models\PriceList;

/**
 * Con listas activas, el precio Menudeo (lista principal) ES el precio
 * de venta: el formulario ya no pide precio base, así que aquí se
 * sincroniza products.sell_price con Menudeo antes de validar.
 * - Viene precio Menudeo: manda sobre cualquier sell_price (viejo/stale).
 * - Solo viene sell_price (clientes API viejos): se refleja en Menudeo.
 * - Sin listas activas no se toca nada y sell_price sigue requerido.
 */
trait SyncsPrimaryPriceListPrice
{
    protected function prepareForValidation(): void
    {
        if ($this->boolean('is_composite')) {
            return;
        }

        $primary = PriceList::primary();
        if (! $primary) {
            return;
        }

        $prices = (array) $this->input('price_list_prices', []);
        $primaryPrice = $prices[$primary->id] ?? $prices[(string) $primary->id] ?? null;

        if ($primaryPrice !== null && $primaryPrice !== '') {
            $this->merge(['sell_price' => $primaryPrice]);
        } elseif ($this->filled('sell_price')) {
            $prices[$primary->id] = $this->input('sell_price');
            $this->merge(['price_list_prices' => $prices]);
        }
    }
}
