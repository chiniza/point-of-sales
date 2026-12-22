<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CfdiInvoice extends Model
{
    protected $fillable = [
        'transaction_id', 'customer_id', 'warehouse_id', 'created_by', 'tipo',
        'es_global', 'serie', 'folio', 'fecha', 'emisor_rfc', 'emisor_nombre',
        'emisor_regimen', 'lugar_expedicion', 'receptor_rfc', 'receptor_nombre', 'receptor_email',
        'receptor_regimen', 'receptor_cp', 'uso_cfdi', 'metodo_pago', 'forma_pago',
        'moneda', 'subtotal', 'descuento', 'total_impuestos_trasladados', 'total',
        'global_periodicidad', 'global_meses', 'global_anio', 'status', 'uuid',
        'xml', 'xml_timbrado', 'pac_driver', 'pac_response', 'pac_error',
        'cancel_motivo', 'cancel_folio_sustitucion', 'cancelled_at',
    ];

    protected $casts = [
        'es_global' => 'boolean',
        'fecha' => 'datetime',
        'cancelled_at' => 'datetime',
        'subtotal' => 'decimal:2',
        'descuento' => 'decimal:2',
        'total_impuestos_trasladados' => 'decimal:2',
        'total' => 'decimal:2',
        'pac_response' => 'array',
    ];

    public function items()
    {
        return $this->hasMany(CfdiInvoiceItem::class);
    }

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function globalTickets()
    {
        return $this->belongsToMany(Transaction::class, 'cfdi_global_tickets');
    }

    public function payments()
    {
        return $this->hasMany(CfdiPayment::class);
    }

    public function isTimbrada(): bool
    {
        return $this->status === 'timbrada' && ! empty($this->uuid);
    }
}
