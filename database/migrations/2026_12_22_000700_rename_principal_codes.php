<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Códigos indonesios de la sucursal/almacén central → español.
     * PUSAT (multi) y UTM/WH-UTM (single) pasan a PRINCIPAL.
     * Solo renombra si PRINCIPAL no existe ya en esa tabla (sin duplicar).
     */
    public function up(): void
    {
        $this->rename('outlets', ['PUSAT', 'UTM']);
        $this->rename('warehouses', ['PUSAT', 'WH-UTM']);
    }

    public function down(): void
    {
        // Sin reversa: el código anterior dependía del modo de instalación.
    }

    private function rename(string $table, array $oldCodes): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        if (DB::table($table)->where('code', 'PRINCIPAL')->exists()) {
            return;
        }

        DB::table($table)
            ->whereIn('code', $oldCodes)
            ->update(['code' => 'PRINCIPAL', 'updated_at' => now()]);
    }
};
