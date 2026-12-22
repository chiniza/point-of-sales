<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Unidades sembradas originalmente en indonesio/inglés → español.
     * Solo renombra filas que aún tienen el nombre sembrado (respeta
     * nombres personalizados) y nunca inserta, así no duplica.
     */
    private array $renames = [
        // code => [nombre sembrado, nombre en español, símbolo]
        'PCS' => ['Pieces', 'Pieza', 'pza'],
        'BOX' => ['Box', 'Caja', 'caja'],
        'KARTON' => ['Karton', 'Cartón', 'ctn'],
        'KG' => ['Kilogram', 'Kilogramo', 'kg'],
        'LITER' => ['Liter', 'Litro', 'l'],
        'METER' => ['Meter', 'Metro', 'm'],
        'PAK' => ['Pak', 'Paquete', 'paq'],
        'DUS' => ['Dus', 'Caja chica', 'caja chica'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('units')) {
            return;
        }

        foreach ($this->renames as $code => [$seeded, $spanish, $symbol]) {
            DB::table('units')
                ->where('code', $code)
                ->where('name', $seeded)
                ->update(['name' => $spanish, 'symbol' => $symbol, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('units')) {
            return;
        }

        $symbols = [
            'PCS' => 'pcs', 'BOX' => 'box', 'KARTON' => 'karton', 'KG' => 'kg',
            'LITER' => 'ltr', 'METER' => 'm', 'PAK' => 'pak', 'DUS' => 'dus',
        ];

        foreach ($this->renames as $code => [$seeded, $spanish]) {
            DB::table('units')
                ->where('code', $code)
                ->where('name', $spanish)
                ->update(['name' => $seeded, 'symbol' => $symbols[$code], 'updated_at' => now()]);
        }
    }
};
