<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CfdiInvoiceItem extends Model
{
    protected $fillable = [
        'cfdi_invoice_id', 'transaction_detail_id', 'clave_prod_serv', 'cantidad',
        'clave_unidad', 'descripcion', 'valor_unitario', 'importe', 'descuento',
        'objeto_imp', 'tax_rate', 'tax_base', 'tax_importe',
    ];

    protected $casts = [
        'cantidad' => 'decimal:4',
        'valor_unitario' => 'decimal:6',
        'importe' => 'decimal:2',
        'descuento' => 'decimal:2',
        'tax_rate' => 'decimal:4',
        'tax_base' => 'decimal:2',
        'tax_importe' => 'decimal:2',
    ];

    public function invoice()
    {
        return $this->belongsTo(CfdiInvoice::class, 'cfdi_invoice_id');
    }
}
