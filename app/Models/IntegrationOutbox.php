<?php
namespace App\Models; use Illuminate\Database\Eloquent\Model;
class IntegrationOutbox extends Model { protected $table="integration_outbox"; protected $guarded=[]; protected $casts=['payload'=>'array','available_at'=>'datetime','sent_at'=>'datetime']; }
