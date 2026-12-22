<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CfdiPayment extends Model
{
    protected $fillable = [
        'cfdi_invoice_id', 'fecha_pago', 'forma_pago', 'moneda', 'monto', 'num_operacion',
    ];

    protected $casts = [
        'fecha_pago' => 'datetime',
        'monto' => 'decimal:2',
    ];

    public function invoice()
    {
        return $this->belongsTo(CfdiInvoice::class, 'cfdi_invoice_id');
    }

    public function documents()
    {
        return $this->hasMany(CfdiPaymentDocument::class);
    }
}
