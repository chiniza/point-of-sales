<?php

namespace Tests\Feature\DocumentSeries;

use App\Models\DocumentFolioAllocation;
use App\Models\Quotation;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DocumentSeriesService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DocumentSeriesTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $vh;

    private Warehouse $contry;

    private DocumentSeriesService $series;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->first();
        $admin->markEmailAsVerified();
        $this->actingAs($admin);

        $this->vh = Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
        $this->contry = Warehouse::create(['code' => 'CT', 'name' => 'Contry', 'type' => 'branch', 'is_active' => true, 'sort_order' => 1]);
        $this->series = app(DocumentSeriesService::class);
    }

    public function test_sequential_allocation_per_branch_with_own_prefix(): void
    {
        $this->assertSame('TRX-000001', $this->series->allocate('venta', $this->vh->id));
        $this->assertSame('TRX-000002', $this->series->allocate('venta', $this->vh->id));

        // Contry con prefijo propio y arranque en 100: secuencia limpia.
        $this->series->configure('venta', $this->contry->id, 'TRX-CT-', 100);
        $this->assertSame('TRX-CT-000100', $this->series->allocate('venta', $this->contry->id));
        $this->assertSame('TRX-CT-000101', $this->series->allocate('venta', $this->contry->id));

        // Vista Hermosa no se mueve.
        $this->assertSame('TRX-000003', $this->series->allocate('venta', $this->vh->id));
    }

    public function test_same_prefix_in_other_branch_never_duplicates(): void
    {
        $folios = [
            $this->series->allocate('renta', $this->vh->id),
            $this->series->allocate('renta', $this->contry->id),
            $this->series->allocate('renta', $this->vh->id),
            $this->series->allocate('renta', $this->contry->id),
        ];

        $this->assertSame($folios, array_unique($folios));
        $this->assertSame('REN-000001', $folios[0]);
    }

    public function test_allocation_skips_historical_folios(): void
    {
        Quotation::create(['folio' => 'COT-000001', 'status' => 'borrador', 'total' => 0]);
        Quotation::create(['folio' => 'COT-000002', 'status' => 'borrador', 'total' => 0]);

        $this->assertSame('COT-000003', $this->series->allocate('cotizacion', $this->vh->id));
    }

    public function test_configure_rejects_next_not_greater_than_last_used(): void
    {
        $this->series->allocate('venta', $this->vh->id);
        $this->series->allocate('venta', $this->vh->id);

        try {
            $this->series->configure('venta', $this->vh->id, 'TRX-', 2);
            $this->fail('Debió rechazar siguiente <= último usado');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('next_number', $e->errors());
        }

        // Saltar hacia adelante sí se puede.
        $series = $this->series->configure('venta', $this->vh->id, 'TRX-', 500);
        $this->assertSame('TRX-000500', $series->next_folio);
        $this->assertSame('TRX-000500', $this->series->allocate('venta', $this->vh->id));
    }

    public function test_configure_rejects_colliding_candidate_and_digit_prefix(): void
    {
        $this->series->allocate('renta', $this->vh->id); // REN-000001

        try {
            $this->series->configure('renta', $this->contry->id, 'REN-', 1);
            $this->fail('Debió rechazar folio ya existente');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('next_number', $e->errors());
        }

        $this->expectException(ValidationException::class);
        $this->series->configure('renta', $this->contry->id, 'REN2', 1);
    }

    public function test_allocation_ledger_unique_tuple(): void
    {
        $this->series->allocate('venta', $this->vh->id);
        $allocation = DocumentFolioAllocation::first();

        $this->expectException(QueryException::class);
        DocumentFolioAllocation::create([
            'document_series_id' => $allocation->document_series_id,
            'warehouse_id' => $allocation->warehouse_id,
            'document_type' => $allocation->document_type,
            'prefix' => $allocation->prefix,
            'number' => $allocation->number,
            'folio' => 'OTRO-000001',
        ]);
    }

    public function test_no_branch_returns_null_for_legacy_fallback(): void
    {
        $this->assertNull($this->series->allocate('venta', null));
    }

    public function test_web_and_api_configuration(): void
    {
        $this->get(route('settings.document-series.index'))->assertOk();

        $this->put(route('settings.document-series.update', [$this->vh->id, 'renta']), [
            'prefix' => 'REN-VH-', 'next_number' => 10,
        ])->assertSessionHasNoErrors();
        $this->assertSame('REN-VH-000010', $this->series->allocate('renta', $this->vh->id));

        Sanctum::actingAs(User::where('email', 'arya@gmail.com')->first(), ['*']);
        $this->getJson('/api/v1/settings/document-series?warehouse_id='.$this->contry->id)
            ->assertOk()
            ->assertJsonPath('data.series.0.warehouse_id', $this->contry->id);
        $this->putJson("/api/v1/settings/document-series/{$this->contry->id}/renta", [
            'prefix' => 'REN-CT-', 'next_number' => 1,
        ])->assertOk()->assertJsonPath('data.next_folio', 'REN-CT-000001');
        $this->assertSame('REN-CT-000001', $this->series->allocate('renta', $this->contry->id));

        // Sin la ability de settings no se lee ni se configura.
        Sanctum::actingAs(User::where('email', 'arya@gmail.com')->first(), ['rentals-access']);
        $this->getJson('/api/v1/settings/document-series')->assertForbidden();
    }

    public function test_concurrent_allocations_never_duplicate(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl no disponible');
        }

        $path = tempnam(sys_get_temp_dir(), 'series_conc_');
        $originalDefault = config('database.default');
        config(['database.connections.series_conc' => [
            'driver' => 'sqlite', 'database' => $path, 'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        DB::setDefaultConnection('series_conc');

        try {
            Schema::create('warehouses', function ($table) {
                $table->id();
                $table->string('code')->nullable();
                $table->string('name')->nullable();
                $table->timestamps();
            });
            (require database_path('migrations/2026_12_22_001100_create_document_series_tables.php'))->up();
            // Tablas documento que allocate() consulta para saltar folios
            // históricos: basta la columna folio.
            Schema::create('transactions', function ($table) {
                $table->id();
                $table->string('invoice')->nullable();
            });
            DB::table('warehouses')->insert(['id' => 1, 'code' => 'VH', 'name' => 'Vista Hermosa']);
            DB::statement('PRAGMA journal_mode = WAL');
            DB::disconnect();

            $children = 4;
            $perChild = 15;
            $pids = [];
            for ($c = 0; $c < $children; $c++) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    // Hijo: conexión propia y a asignar en paralelo.
                    DB::purge('series_conc');
                    DB::reconnect('series_conc');
                    DB::statement('PRAGMA busy_timeout = 5000');
                    $folios = [];
                    for ($i = 0; $i < $perChild; $i++) {
                        $folios[] = app(DocumentSeriesService::class)->allocate('venta', 1);
                    }
                    file_put_contents($path.'.child'.$c, implode("\n", $folios));
                    exit(0);
                }
                $pids[] = $pid;
            }
            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
                $this->assertSame(0, pcntl_wexitstatus($status));
            }

            $all = [];
            for ($c = 0; $c < $children; $c++) {
                $all = array_merge($all, file($path.'.child'.$c, FILE_IGNORE_NEW_LINES));
                @unlink($path.'.child'.$c);
            }

            $this->assertCount($children * $perChild, $all);
            $this->assertSame($all, array_unique($all), 'Folios duplicados en concurrencia');
            sort($all);
            $this->assertSame('TRX-000001', $all[0]);
            $this->assertSame('TRX-000060', $all[59]);
        } finally {
            DB::disconnect('series_conc');
            DB::setDefaultConnection($originalDefault);
            @unlink($path);
            @unlink($path.'-wal');
            @unlink($path.'-shm');
        }
    }
}
