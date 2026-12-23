<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  $add=function($table,$cols){ if(Schema::hasTable($table)) Schema::table($table,function(Blueprint $t) use($table,$cols){ foreach($cols as $name=>$fn) if(!Schema::hasColumn($table,$name)) $fn($t); }); };
  $add('payables',['warehouse_id'=>fn($t)=>$t->unsignedBigInteger('warehouse_id')->nullable()->index(),'supplier_invoice_uuid'=>fn($t)=>$t->string('supplier_invoice_uuid',36)->nullable()->unique(),'supplier_invoice_total_cents'=>fn($t)=>$t->bigInteger('supplier_invoice_total_cents')->nullable(),'match_status'=>fn($t)=>$t->string('match_status',30)->default('pending_invoice')->index(),'matched_by'=>fn($t)=>$t->unsignedBigInteger('matched_by')->nullable(),'matched_at'=>fn($t)=>$t->timestamp('matched_at')->nullable()]);
  $add('customers',['tipo_persona'=>fn($t)=>$t->string('tipo_persona',1)->nullable()]);
  $add('stock_opnames',['blind_count'=>fn($t)=>$t->boolean('blind_count')->default(true),'scheduled_for'=>fn($t)=>$t->date('scheduled_for')->nullable()->index(),'assigned_to'=>fn($t)=>$t->unsignedBigInteger('assigned_to')->nullable(),'approved_by'=>fn($t)=>$t->unsignedBigInteger('approved_by')->nullable()]);
  $add('stock_opname_items',['is_trap'=>fn($t)=>$t->boolean('is_trap')->default(false)]);
  $add('stock_transfers',['received_by'=>fn($t)=>$t->unsignedBigInteger('received_by')->nullable(),'discrepancy_status'=>fn($t)=>$t->string('discrepancy_status',30)->nullable()->index()]);
  $add('stock_transfer_items',['received_qty'=>fn($t)=>$t->integer('received_qty')->nullable(),'difference_reason'=>fn($t)=>$t->string('difference_reason')->nullable()]);
  $add('cashier_shifts',['opening_denominations'=>fn($t)=>$t->json('opening_denominations')->nullable(),'closing_denominations'=>fn($t)=>$t->json('closing_denominations')->nullable(),'blind_close'=>fn($t)=>$t->boolean('blind_close')->default(true)]);
  if(!Schema::hasTable('idempotency_keys')) Schema::create('idempotency_keys',function(Blueprint $t){$t->id();$t->string('scope',80)->index();$t->string('key')->unique();$t->string('request_hash',64);$t->string('status',20)->default('completed');$t->json('response')->nullable();$t->timestamps();});
 }
 public function down(): void { Schema::dropIfExists('idempotency_keys'); }
};
