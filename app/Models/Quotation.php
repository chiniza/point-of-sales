<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Quotation extends Model
{
    public const STATUSES = ['borrador','enviada','aceptada','vencida','convertida'];
    protected $fillable = ['folio','customer_id','warehouse_id','price_list_id','created_by','converted_transaction_id','status','valid_until','subtotal','tax_total','discount','total','note'];
    protected $casts = ['valid_until' => 'date'];
    protected $appends = ['effective_status'];
    public function items() { return $this->hasMany(QuotationItem::class); }
    public function customer() { return $this->belongsTo(Customer::class); }
    public function warehouse() { return $this->belongsTo(Warehouse::class); }
    public function priceList() { return $this->belongsTo(PriceList::class); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
    public function getEffectiveStatusAttribute(): string
    {
        if (! in_array($this->status, ['convertida','aceptada'], true) && $this->valid_until && $this->valid_until->isPast()) {
            return 'vencida';
        }
        return $this->status;
    }
}
