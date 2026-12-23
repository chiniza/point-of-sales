<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('stock_opnames', 'blind_count')) {
            return;
        }

        // Conteo ciego es opt-in: el default true dejaba todo opname normal
        // imposible de finalizar (exige trampa en cero y otro aprobador, sin
        // UI para pedirlo). Los borradores sin trampa vuelven a conteo normal.
        DB::table('stock_opnames')
            ->where('status', 'draft')
            ->where('blind_count', true)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('stock_opname_items')
                    ->whereColumn('stock_opname_items.stock_opname_id', 'stock_opnames.id')
                    ->where('stock_opname_items.is_trap', true);
            })
            ->update(['blind_count' => false]);
    }

    public function down(): void
    {
        // Sin reversa: no se puede distinguir opt-in de default anterior.
    }
};
