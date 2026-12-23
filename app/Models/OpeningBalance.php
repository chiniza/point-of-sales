<?php
namespace App\Models; use Illuminate\Database\Eloquent\Model;
class OpeningBalance extends Model { protected $guarded=[]; protected $casts=['detail'=>'array','as_of'=>'date','signed_at'=>'datetime','amount_cents'=>'integer'];
 protected static function booted(): void { static::updating(fn()=>throw new \LogicException('Saldo de apertura inmutable; usa documento de ajuste.')); static::deleting(fn()=>throw new \LogicException('Saldo de apertura inmutable.')); } }
