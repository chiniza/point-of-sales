<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('commission_rate', 5, 2)->default(2.5)->after('locale');
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('salesperson_id')->nullable()->after('cashier_id')->constrained('users')->nullOnDelete();
            $table->decimal('commission_rate', 5, 2)->nullable()->after('grand_total');
            $table->decimal('commission_amount', 14, 2)->nullable()->after('commission_rate');
        });
        Schema::create('transaction_commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->decimal('share_percent', 5, 2)->default(100);
            $table->decimal('commission_rate', 5, 2)->default(2.5);
            $table->decimal('commission_amount', 14, 2)->default(0);
            $table->timestamps();
            $table->unique(['transaction_id', 'user_id']);
        });
        // Permisos solo super-admin (la BD desplegada ya tiene roles sembrados).
        foreach (['commissions-access', 'commissions-update'] as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        }
        $roleId = DB::table('roles')->where('name', 'super-admin')->value('id');
        if ($roleId) {
            foreach (DB::table('permissions')->whereIn('name', ['commissions-access', 'commissions-update'])->pluck('id') as $pid) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $pid, 'role_id' => $roleId]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_commissions');
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('salesperson_id');
            $table->dropColumn(['commission_rate', 'commission_amount']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('commission_rate'));
        DB::table('permissions')->whereIn('name', ['commissions-access', 'commissions-update'])->delete();
    }
};
