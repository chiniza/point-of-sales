<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Caja de una sucursal: una sucursal (warehouse operativo + outlet) puede
 * tener varias, cada una con su turno abierto, su impresora 58/80 y su
 * serie de ticket de venta propia.
 */
class CashRegister extends Model
{
    use HasFactory;

    public const PAPER_SIZES = [58, 80];

    public const PRINTER_MODES = ['usb', 'network'];

    protected $fillable = [
        'outlet_id',
        'warehouse_id',
        'name',
        'code',
        'paper_size',
        'printer_name',
        'printer_mode',
        'printer_host',
        'printer_port',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'outlet_id' => 'integer',
            'warehouse_id' => 'integer',
            'paper_size' => 'integer',
            'printer_port' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function cashierShifts(): HasMany
    {
        return $this->hasMany(CashierShift::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function documentSeries(): HasMany
    {
        return $this->hasMany(DocumentSeries::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Papel en el formato que usa el resto del sistema ('58mm'|'80mm'). */
    public function paperSizeLabel(): string
    {
        return ((int) $this->paper_size === 58 ? '58' : '80').'mm';
    }

    /** Prefijo por defecto de la serie de venta de esta caja. */
    public function defaultSeriesPrefix(): string
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9\-_]/', '', (string) $this->code) ?? '');

        return 'TRX-'.($code !== '' ? $code.'-' : '');
    }

    public function openShift(): ?CashierShift
    {
        return $this->cashierShifts()
            ->open()
            ->with('user:id,name')
            ->latest('opened_at')
            ->first();
    }
}
