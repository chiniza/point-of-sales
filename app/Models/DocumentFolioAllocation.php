<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentFolioAllocation extends Model
{
    protected $fillable = [
        'document_series_id', 'warehouse_id', 'cash_register_id', 'document_type',
        'prefix', 'number', 'folio',
    ];

    protected $casts = ['number' => 'integer'];

    public function series()
    {
        return $this->belongsTo(DocumentSeries::class, 'document_series_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
