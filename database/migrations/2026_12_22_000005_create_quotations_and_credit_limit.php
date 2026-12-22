<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('customers', 'credit_limit')) {
            Schema::table('customers', fn (Blueprint $t) => $t->unsignedBigInteger('credit_limit')->nullable());
        }
        if (! Schema::hasTable('quotations')) {
            Schema::create('quotations', function (Blueprint $t) {
                $t->id();
                $t->string('folio')->unique();
                $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
                $t->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
                $t->foreignId('price_list_id')->nullable()->constrained()->nullOnDelete();
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->foreignId('converted_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $t->string('status')->default('borrador'); // borrador|enviada|aceptada|vencida|convertida
                $t->date('valid_until')->nullable();
                $t->unsignedBigInteger('subtotal')->default(0);
                $t->unsignedBigInteger('tax_total')->default(0);
                $t->unsignedBigInteger('discount')->default(0);
                $t->unsignedBigInteger('total')->default(0);
                $t->text('note')->nullable();
                $t->timestamps();
            });
            Schema::create('quotation_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('quotation_id')->constrained()->cascadeOnDelete();
                $t->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
                $t->string('description');
                $t->unsignedInteger('qty')->default(1);
                $t->unsignedBigInteger('unit_price')->default(0);
                $t->decimal('tax_rate', 5, 2)->default(16);
                $t->unsignedBigInteger('line_total')->default(0);
                $t->timestamps();
            });
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['quotations-access','quotations-create','quotations-update','quotations-convert'] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        foreach (Role::whereIn('name', ['super-admin','manager','cashier'])->get() as $role) {
            $role->givePermissionTo(['quotations-access','quotations-create','quotations-update','quotations-convert']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void
    {
        Schema::dropIfExists('quotation_items');
        Schema::dropIfExists('quotations');
        if (Schema::hasColumn('customers', 'credit_limit')) {
            Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('credit_limit'));
        }
    }
};
