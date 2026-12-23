<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  if (!Schema::hasTable('erp_exceptions')) Schema::create('erp_exceptions', function (Blueprint $t) {
   $t->id(); $t->string('kind',30)->index(); $t->string('status',20)->default('open')->index();
   $t->unsignedBigInteger('warehouse_id')->nullable()->index(); $t->string('document_type',40)->nullable()->index(); $t->unsignedBigInteger('document_id')->nullable();
   $t->bigInteger('amount_cents')->default(0); $t->unsignedBigInteger('owner_id')->nullable()->index(); $t->unsignedBigInteger('created_by')->nullable();
   $t->timestamp('due_at')->nullable()->index(); $t->text('detail')->nullable(); $t->text('resolution')->nullable();
   $t->unsignedBigInteger('resolved_by')->nullable(); $t->timestamp('resolved_at')->nullable(); $t->timestamps();
  });
  if (!Schema::hasTable('period_closings')) Schema::create('period_closings', function (Blueprint $t) {
   $t->id(); $t->string('kind',20)->index(); $t->unsignedBigInteger('warehouse_id')->nullable()->index();
   $t->date('starts_on'); $t->date('ends_on'); $t->string('status',20)->default('closed')->index(); $t->integer('version')->default(1);
   $t->json('snapshot'); $t->string('snapshot_hash',64)->index(); $t->unsignedBigInteger('closed_by')->nullable(); $t->timestamp('closed_at')->nullable();
   $t->text('reopen_reason')->nullable(); $t->unsignedBigInteger('reopened_by')->nullable(); $t->timestamp('reopened_at')->nullable(); $t->timestamps();
   $t->unique(['kind','warehouse_id','starts_on','ends_on','version']);
  });
  if (!Schema::hasTable('external_refs')) Schema::create('external_refs', function (Blueprint $t) {
   $t->id(); $t->string('system',30)->index(); $t->string('external_id')->index(); $t->string('origin',30)->index();
   $t->string('document_type',40)->index(); $t->unsignedBigInteger('document_id')->nullable(); $t->string('payload_hash',64); $t->json('payload')->nullable(); $t->timestamps();
   $t->unique(['system','external_id']);
  });
  if (!Schema::hasTable('integration_outbox')) Schema::create('integration_outbox', function (Blueprint $t) {
   $t->id(); $t->string('system',30)->index(); $t->string('event',60)->index(); $t->string('idempotency_key')->unique();
   $t->json('payload'); $t->string('status',20)->default('pending')->index(); $t->integer('attempts')->default(0);
   $t->timestamp('available_at')->nullable()->index(); $t->timestamp('sent_at')->nullable(); $t->text('last_error')->nullable(); $t->timestamps();
  });
  if (!Schema::hasTable('opening_balances')) Schema::create('opening_balances', function (Blueprint $t) {
   $t->id(); $t->string('kind',30)->index(); $t->unsignedBigInteger('warehouse_id')->nullable()->index();
   $t->date('as_of'); $t->bigInteger('amount_cents'); $t->json('detail')->nullable(); $t->string('snapshot_hash',64)->index();
   $t->unsignedBigInteger('prepared_by'); $t->unsignedBigInteger('signed_by'); $t->timestamp('signed_at'); $t->timestamps();
   $t->unique(['kind','warehouse_id','as_of']);
  });
 }
 public function down(): void { foreach (['opening_balances','integration_outbox','external_refs','period_closings','erp_exceptions'] as $t) Schema::dropIfExists($t); }
};
