<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // % de comisión propio de la lista (ej. Mayoreo menor); null = % del vendedor.
        Schema::table('price_lists', function (Blueprint $table) {
            $table->decimal('commission_rate', 5, 2)->nullable()->after('priority');
        });
        // Marca explícita de comisión compartida entre varios vendedores.
        Schema::table('transactions', function (Blueprint $table) {
            $table->boolean('commission_is_shared')->default(false)->after('commission_amount');
        });
        DB::table('transactions')
            ->whereIn('id', DB::table('transaction_commissions')
                ->select('transaction_id')->groupBy('transaction_id')->havingRaw('COUNT(*) > 1'))
            ->update(['commission_is_shared' => true]);
    }

    public function down(): void
    {
        Schema::table('price_lists', fn (Blueprint $table) => $table->dropColumn('commission_rate'));
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('commission_is_shared'));
    }
};
