<?php
namespace App\Models; use Illuminate\Database\Eloquent\Model;
class ErpException extends Model { protected $guarded=[]; protected $casts=['amount_cents'=>'integer','due_at'=>'datetime','resolved_at'=>'datetime']; }
