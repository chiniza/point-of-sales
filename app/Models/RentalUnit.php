<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RentalUnit extends Model
{
    public const STATUSES = ['disponible', 'rentado', 'mantenimiento', 'baja'];

    protected $fillable = ['product_id', 'warehouse_id', 'serial_number', 'status', 'daily_rate', 'weekly_rate', 'monthly_rate', 'deposit_amount', 'late_fee_per_day', 'condition_notes'];

    protected $casts = ['daily_rate' => 'float', 'weekly_rate' => 'float', 'monthly_rate' => 'float', 'deposit_amount' => 'float', 'late_fee_per_day' => 'float'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function rentals()
    {
        return $this->hasMany(Rental::class);
    }

    public function rateFor(string $type): float
    {
        return (float) match ($type) {
            'semana' => $this->weekly_rate,
            'mes' => $this->monthly_rate,
            default => $this->daily_rate,
        };
    }
}
