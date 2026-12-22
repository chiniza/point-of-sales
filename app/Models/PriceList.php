<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceList extends Model
{
    protected $fillable = ['name', 'slug', 'outlet_id', 'customer_scope', 'customer_segment_id', 'is_active', 'priority', 'commission_rate', 'notes'];

    protected function casts(): array
    {
        return ['outlet_id' => 'integer', 'is_active' => 'boolean', 'priority' => 'integer', 'commission_rate' => 'decimal:2'];
    }

    public function items()
    {
        return $this->hasMany(PriceListItem::class);
    }

    public function segment()
    {
        return $this->belongsTo(CustomerSegment::class);
    }

    public function scopeActive($q)
    {
        $q->where('is_active', true);
    }

    /**
     * Lista principal de venta (Menudeo): su precio es el precio de
     * venta del producto. Sin Menudeo activa, la primera lista activa.
     */
    public static function primary(): ?self
    {
        return static::active()->where('slug', 'menudeo')->first()
            ?? static::active()->orderBy('priority')->orderBy('name')->first();
    }
}
