<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  if (!Schema::hasTable('stock_reservations')) Schema::create('stock_reservations', function (Blueprint $t) {
   $t->id(); $t->string('kind',20)->index(); // layaway|cross_branch
   $t->string('folio',40)->unique(); $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
   $t->foreignId('product_id')->constrained()->cascadeOnDelete();
   $t->foreignId('source_warehouse_id')->constrained('warehouses')->cascadeOnDelete();
   $t->foreignId('selling_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
   $t->integer('qty'); $t->bigInteger('total_cents')->default(0); $t->bigInteger('advance_cents')->default(0);
   $t->string('status',20)->default('active')->index(); $t->timestamp('expires_at')->nullable()->index();
   $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
   $t->index(['product_id','source_warehouse_id','status']);
  });
  if (!Schema::hasTable('whatsapp_consents')) Schema::create('whatsapp_consents', function (Blueprint $t) {
   $t->id(); $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
   $t->string('purpose',20)->index(); // transactional|collections|promos
   $t->boolean('granted')->default(false); $t->string('source',40)->nullable();
   $t->timestamp('granted_at')->nullable(); $t->timestamp('revoked_at')->nullable(); $t->timestamps();
   $t->unique(['customer_id','purpose']);
  });
  if (!Schema::hasTable('print_jobs')) Schema::create('print_jobs', function (Blueprint $t) {
   $t->id(); $t->string('idempotency_key')->unique();
   $t->foreignId('cash_register_id')->nullable()->constrained()->nullOnDelete();
   $t->string('document_type',40)->index(); $t->unsignedBigInteger('document_id')->nullable();
   $t->string('kind',20)->default('original'); // original|copy
   $t->boolean('open_drawer')->default(false); $t->string('status',20)->default('pending')->index();
   $t->integer('attempts')->default(0); $t->timestamp('printed_at')->nullable(); $t->text('last_error')->nullable();
   $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
  });
  if (!Schema::hasTable('backup_runs')) Schema::create('backup_runs', function (Blueprint $t) {
   $t->id(); $t->string('disk',40); $t->string('path'); $t->string('sha256',64)->index();
   $t->bigInteger('bytes'); $t->string('status',20)->default('completed')->index();
   $t->timestamp('verified_at')->nullable(); $t->json('manifest')->nullable(); $t->timestamps();
  });
 }
 public function down(): void { Schema::dropIfExists('backup_runs'); Schema::dropIfExists('print_jobs'); Schema::dropIfExists('whatsapp_consents'); Schema::dropIfExists('stock_reservations'); }
};
