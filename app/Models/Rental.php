<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Rental extends Model
{
    public const STATUSES = ['activa', 'devuelta', 'cancelada'];

    protected $fillable = ['folio', 'rental_unit_id', 'customer_id', 'receivable_id', 'warehouse_out_id', 'warehouse_return_id', 'created_by', 'status', 'starts_at', 'due_at', 'returned_at', 'rate_type', 'rate_amount', 'periods', 'rent_total', 'deposit_amount', 'late_fee_per_day', 'late_days', 'late_fee', 'damage_charge', 'deposit_returned', 'notes', 'return_condition'];

    protected $casts = [
        'starts_at' => 'datetime', 'due_at' => 'datetime', 'returned_at' => 'datetime',
        'rate_amount' => 'float', 'rent_total' => 'float', 'deposit_amount' => 'float',
        'late_fee_per_day' => 'float', 'late_fee' => 'float', 'damage_charge' => 'float', 'deposit_returned' => 'float',
    ];

    protected $appends = ['effective_status', 'total_to_collect'];

    public function getEffectiveStatusAttribute(): string
    {
        if ($this->status === 'activa' && $this->due_at && $this->due_at->isPast()) {
            return 'vencida';
        }

        return $this->status;
    }

    /** Renta + depósito al entregar; al devolver, cargos menos depósito. */
    public function getTotalToCollectAttribute(): float
    {
        if ($this->status === 'devuelta') {
            return round(max(0, $this->late_fee + $this->damage_charge - $this->deposit_amount), 2);
        }

        return round($this->rent_total + $this->deposit_amount, 2);
    }

    public function unit()
    {
        return $this->belongsTo(RentalUnit::class, 'rental_unit_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function receivable()
    {
        return $this->belongsTo(Receivable::class);
    }

    public function warehouseOut()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_out_id');
    }

    public function warehouseReturn()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_return_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
