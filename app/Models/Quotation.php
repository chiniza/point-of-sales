<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Quotation extends Model
{
    public const STATUSES = ['borrador', 'enviada', 'aceptada', 'vencida', 'convertida'];

    /**
     * Transiciones manuales permitidas. `vencida` es derivada de la
     * vigencia y `convertida` solo la pone el checkout al completar la
     * venta: ninguna de las dos se asigna a mano.
     */
    public const TRANSITIONS = [
        'borrador' => ['enviada', 'aceptada'],
        'enviada' => ['aceptada', 'borrador'],
        'aceptada' => ['enviada'],
        'vencida' => ['borrador'],
        'convertida' => [],
    ];

    protected $fillable = ['folio', 'customer_id', 'warehouse_id', 'price_list_id', 'created_by', 'converted_transaction_id', 'status', 'valid_until', 'subtotal', 'tax_total', 'discount', 'total', 'note'];

    protected $casts = ['valid_until' => 'date'];

    protected $appends = ['effective_status'];

    public function items()
    {
        return $this->hasMany(QuotationItem::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function priceList()
    {
        return $this->belongsTo(PriceList::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function convertedTransaction()
    {
        return $this->belongsTo(Transaction::class, 'converted_transaction_id');
    }

    /**
     * Vencida cuando la vigencia ya pasó (el día de vigencia completo
     * sigue válida). Una aceptada no vence: el trato ya se cerró y solo
     * falta cobrarla; una convertida tampoco.
     */
    public function isExpired(): bool
    {
        return ! in_array($this->status, ['convertida', 'aceptada'], true)
            && $this->valid_until !== null
            && $this->valid_until->lt(today());
    }

    public function getEffectiveStatusAttribute(): string
    {
        return $this->isExpired() ? 'vencida' : $this->status;
    }

    /** Filtra por estado efectivo (vencida derivada de la vigencia). */
    public function scopeEffectiveStatus(Builder $query, ?string $status): Builder
    {
        if (! $status || ! in_array($status, self::STATUSES, true)) {
            return $query;
        }

        if ($status === 'vencida') {
            return $query->whereNotIn('status', ['convertida', 'aceptada'])
                ->whereNotNull('valid_until')
                ->whereDate('valid_until', '<', today());
        }

        $query->where('status', $status);

        // Borrador/enviada ya vencidas se ven como vencida, no aquí.
        if (in_array($status, ['borrador', 'enviada'], true)) {
            $query->where(fn (Builder $q) => $q->whereNull('valid_until')
                ->orWhereDate('valid_until', '>=', today()));
        }

        return $query;
    }
}
