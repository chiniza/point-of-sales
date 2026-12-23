<?php
namespace App\Models; use Illuminate\Database\Eloquent\Model;
class PeriodClosing extends Model { protected $guarded=[]; protected $casts=['snapshot'=>'array','starts_on'=>'date','ends_on'=>'date','closed_at'=>'datetime','reopened_at'=>'datetime','version'=>'integer']; }
