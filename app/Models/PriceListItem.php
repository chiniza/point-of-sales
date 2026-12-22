<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceListItem extends Model
{
    protected $fillable = ['price_list_id', 'product_id', 'price'];

    protected function casts(): array
    {
        return ['price' => 'integer'];
    }

    protected static function booted(): void
    {
        // El precio de la lista principal (Menudeo) es el precio de venta:
        // editarlo desde cualquier pantalla sincroniza products.sell_price
        // para que POS/API nunca cobren un precio distinto al Menudeo.
        static::saved(function (PriceListItem $item) {
            if ($item->price_list_id !== PriceList::primary()?->id) {
                return;
            }
            $product = $item->product;
            if ($product && ! $product->is_composite && (int) $product->sell_price !== (int) $item->price) {
                $product->update(['sell_price' => (int) $item->price]);
            }
        });
    }

    public function priceList()
    {
        return $this->belongsTo(PriceList::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
