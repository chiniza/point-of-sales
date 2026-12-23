<?php
namespace App\Models; use Illuminate\Database\Eloquent\Model;
class ExternalRef extends Model { protected $guarded=[]; protected $casts=['payload'=>'array']; }
