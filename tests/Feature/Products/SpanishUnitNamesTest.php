<?php

namespace Tests\Feature\Products;

use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SpanishUnitNamesTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_units_are_spanish(): void
    {
        $expected = [
            'PCS' => ['Pieza', 'pza'],
            'BOX' => ['Caja', 'caja'],
            'KARTON' => ['Cartón', 'ctn'],
            'KG' => ['Kilogramo', 'kg'],
            'LITER' => ['Litro', 'l'],
            'METER' => ['Metro', 'm'],
            'PAK' => ['Paquete', 'paq'],
            'DUS' => ['Caja chica', 'caja chica'],
        ];

        $this->assertSame(8, Unit::count());
        foreach ($expected as $code => [$name, $symbol]) {
            $this->assertDatabaseHas('units', ['code' => $code, 'name' => $name, 'symbol' => $symbol]);
        }
    }

    public function test_rename_migration_is_idempotent_and_keeps_custom_names(): void
    {
        // Simula una instalación existente con los nombres sembrados viejos.
        Unit::where('code', 'PCS')->update(['name' => 'Pieces', 'symbol' => 'pcs']);
        Unit::where('code', 'DUS')->update(['name' => 'Dus', 'symbol' => 'dus']);
        Unit::where('code', 'BOX')->update(['name' => 'Caja grande', 'symbol' => 'cg']);

        $migration = require database_path('migrations/2026_12_22_000600_spanish_unit_names.php');
        $migration->up();
        $migration->up();

        $this->assertSame(8, Unit::count());
        $this->assertDatabaseHas('units', ['code' => 'PCS', 'name' => 'Pieza', 'symbol' => 'pza']);
        $this->assertDatabaseHas('units', ['code' => 'DUS', 'name' => 'Caja chica', 'symbol' => 'caja chica']);
        $this->assertDatabaseHas('units', ['code' => 'BOX', 'name' => 'Caja grande', 'symbol' => 'cg']);
    }
}
