<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::table('product_batches', function (Blueprint $t) {
   if (!Schema::hasColumn('product_batches','status')) $t->string('status',20)->default('available')->index();
   if (!Schema::hasColumn('product_batches','unit_cost_cents')) $t->bigInteger('unit_cost_cents')->default(0);
  });
  Schema::table('stock_mutations', function (Blueprint $t) {
   if (!Schema::hasColumn('stock_mutations','product_batch_id')) $t->foreignId('product_batch_id')->nullable()->constrained()->nullOnDelete();
   if (!Schema::hasColumn('stock_mutations','unit_cost_cents')) $t->bigInteger('unit_cost_cents')->default(0);
   if (!Schema::hasColumn('stock_mutations','value_cents')) $t->bigInteger('value_cents')->default(0);
   if (!Schema::hasColumn('stock_mutations','reason_code')) $t->string('reason_code',40)->nullable()->index();
  });
  if (!Schema::hasTable('money_entries')) Schema::create('money_entries', function (Blueprint $t) {
   $t->id(); $t->string('idempotency_key')->unique(); $t->string('account_type',30)->index();
   $t->unsignedBigInteger('account_id')->nullable(); $t->unsignedBigInteger('warehouse_id')->nullable()->index();
   $t->string('document_type',40)->index(); $t->unsignedBigInteger('document_id')->nullable();
   $t->bigInteger('amount_cents'); $t->string('currency',3)->default('MXN');
   $t->date('document_date'); $t->date('posting_date'); $t->date('due_date')->nullable();
   $t->string('method',30)->nullable(); $t->string('reference')->nullable();
   $t->unsignedBigInteger('created_by')->nullable(); $t->unsignedBigInteger('approved_by')->nullable();
   $t->timestamps(); $t->index(['document_type','document_id']);
  });
 }
 public function down(): void { Schema::dropIfExists('money_entries'); }
};
