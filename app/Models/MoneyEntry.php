<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class MoneyEntry extends Model {
 protected $guarded=[];
 protected $casts=['amount_cents'=>'integer','document_date'=>'date','posting_date'=>'date','due_date'=>'date'];
 protected static function booted(): void {
  static::updating(fn () => throw new \LogicException('money_entries es inmutable; usa reversa.'));
  static::deleting(fn () => throw new \LogicException('money_entries es inmutable; usa reversa.'));
 }
}
