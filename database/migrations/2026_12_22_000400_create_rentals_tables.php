<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('serial_number')->unique();
            $table->string('status')->default('disponible'); // disponible|rentado|mantenimiento|baja
            $table->decimal('daily_rate', 12, 2)->default(0);
            $table->decimal('weekly_rate', 12, 2)->default(0);
            $table->decimal('monthly_rate', 12, 2)->default(0);
            $table->decimal('deposit_amount', 12, 2)->default(0);
            $table->decimal('late_fee_per_day', 12, 2)->default(0);
            $table->text('condition_notes')->nullable();
            $table->timestamps();
            $table->index(['status', 'warehouse_id']);
        });

        Schema::create('rentals', function (Blueprint $table) {
            $table->id();
            $table->string('folio')->nullable()->unique();
            $table->foreignId('rental_unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_out_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('warehouse_return_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('activa'); // activa|devuelta|cancelada
            $table->dateTime('starts_at');
            $table->dateTime('due_at');
            $table->dateTime('returned_at')->nullable();
            $table->string('rate_type'); // dia|semana|mes
            $table->decimal('rate_amount', 12, 2);
            $table->unsignedInteger('periods')->default(1);
            $table->decimal('rent_total', 12, 2)->default(0);
            $table->decimal('deposit_amount', 12, 2)->default(0);
            $table->decimal('late_fee_per_day', 12, 2)->default(0);
            $table->unsignedInteger('late_days')->default(0);
            $table->decimal('late_fee', 12, 2)->default(0);
            $table->decimal('damage_charge', 12, 2)->default(0);
            $table->decimal('deposit_returned', 12, 2)->nullable();
            $table->text('notes')->nullable();
            $table->text('return_condition')->nullable();
            $table->timestamps();
            $table->index(['status', 'due_at']);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['rentals-access', 'rentals-create', 'rentals-update'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        foreach (Role::whereIn('name', ['super-admin', 'manager', 'cashier'])->get() as $role) {
            $role->givePermissionTo(['rentals-access', 'rentals-create', 'rentals-update']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('rentals');
        Schema::dropIfExists('rental_units');
    }
};
