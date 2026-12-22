<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CfdiPaymentDocument extends Model
{
    protected $fillable = [
        'cfdi_payment_id', 'related_invoice_id', 'uuid_documento', 'serie', 'folio',
        'moneda', 'num_parcialidad', 'imp_saldo_ant', 'imp_pagado',
        'imp_saldo_insoluto', 'objeto_imp', 'tax_rate', 'tax_base', 'tax_importe',
    ];

    protected $casts = [
        'imp_saldo_ant' => 'decimal:2',
        'imp_pagado' => 'decimal:2',
        'imp_saldo_insoluto' => 'decimal:2',
        'tax_rate' => 'decimal:4',
        'tax_base' => 'decimal:2',
        'tax_importe' => 'decimal:2',
    ];

    public function payment()
    {
        return $this->belongsTo(CfdiPayment::class, 'cfdi_payment_id');
    }

    public function relatedInvoice()
    {
        return $this->belongsTo(CfdiInvoice::class, 'related_invoice_id');
    }
}
