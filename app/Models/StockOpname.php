<?php

namespace App\Models;

use App\Enums\StockOpnameStatus;
use App\Models\Concerns\HasDateRangeScope;
use App\Models\Concerns\HasStatusFilterScope;
use App\Models\Concerns\HasWarehouseScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StockOpname extends Model
{
    use HasDateRangeScope;
    use HasFactory;
    use HasStatusFilterScope;
    use HasWarehouseScope;

    protected $fillable = [
        'code',
        'warehouse_id',
        'status',
        'notes',
        'created_by',
        'finalized_by',
        'finalized_at','blind_count','scheduled_for','assigned_to','approved_by',
    ];

    // Conteo ciego opt-in explícito; default de BD (true) no debe atrapar
    // opnames normales sin trampa ni segundo aprobador.
    protected $attributes = [
        'blind_count' => false,
    ];

    protected $casts = [
        'id' => 'integer',
        'created_by' => 'integer',
        'finalized_by' => 'integer',
        'finalized_at' => 'datetime',
        'status' => StockOpnameStatus::class,'blind_count'=>'boolean','scheduled_for'=>'date',
    ];

    public function items()
    {
        return $this->hasMany(StockOpnameItem::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function finalizer()
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    public function isDraft(): bool
    {
        return $this->status === StockOpnameStatus::Draft;
    }
}
