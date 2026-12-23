<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentSeries extends Model
{
    protected $table = 'document_series';

    protected $fillable = [
        'warehouse_id', 'cash_register_id', 'document_type', 'prefix',
        'next_number', 'last_number', 'padding',
    ];

    protected $casts = [
        'next_number' => 'integer',
        'last_number' => 'integer',
        'padding' => 'integer',
    ];

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function cashRegister()
    {
        return $this->belongsTo(CashRegister::class);
    }

    public function allocations()
    {
        return $this->hasMany(DocumentFolioAllocation::class);
    }

    public function format(int $number): string
    {
        return $this->prefix.str_pad((string) $number, max(1, (int) $this->padding), '0', STR_PAD_LEFT);
    }

    public function getNextFolioAttribute(): string
    {
        return $this->format((int) $this->next_number);
    }
}
