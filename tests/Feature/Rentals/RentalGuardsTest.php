<?php

namespace Tests\Feature\Rentals;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Rental;
use App\Models\RentalUnit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\RentalService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P0-9: la API no libera una unidad rentada ni la cambia de sucursal,
 * los overrides exigen rentals-override + auditoría, los periodos son
 * ceil y cancelar vencida descuenta la mora del depósito.
 */
class RentalGuardsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashier;

    private Warehouse $vh;

    private Warehouse $contry;

    private Customer $customer;

    private RentalUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
        $this->cashier->markEmailAsVerified();

        $this->vh = Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
        $this->contry = Warehouse::create(['code' => 'CT', 'name' => 'Contry', 'type' => 'branch', 'is_active' => true, 'sort_order' => 1]);
        $category = Category::create(['name' => 'Rentas', 'description' => 'x']);
        $product = Product::create(['title' => 'Silla de ruedas', 'category_id' => $category->id, 'buy_price' => 1000, 'sell_price' => 2000, 'stock' => 0, 'tax_rate' => 0, 'sku' => 'SR-1', 'barcode' => 'SR-1']);
        $this->customer = Customer::create(['name' => 'Cliente Renta', 'no_telp' => '8112345678', 'rfc' => 'XAXX010101001']);
        $this->unit = RentalUnit::create([
            'product_id' => $product->id, 'warehouse_id' => $this->vh->id, 'serial_number' => 'SERIE-001',
            'daily_rate' => 100, 'weekly_rate' => 500, 'monthly_rate' => 1500,
            'deposit_amount' => 1000, 'late_fee_per_day' => 150,
        ]);
    }

    private function rentAsAdmin(array $overrides = []): Rental
    {
        Sanctum::actingAs($this->admin, ['*']);
        $this->postJson('/api/v1/rentals', array_merge([
            'rental_unit_id' => $this->unit->id,
            'customer_id' => $this->customer->id,
            'starts_at' => now()->toDateTimeString(),
            'due_at' => now()->addDays(3)->toDateTimeString(),
            'rate_type' => 'dia',
        ], $overrides))->assertCreated();

        return Rental::latest('id')->firstOrFail();
    }

    public function test_api_cannot_release_or_move_rented_unit(): void
    {
        $this->rentAsAdmin();
        $this->assertSame('rentado', $this->unit->fresh()->status);

        // Liberarla por API (doble renta) ya no pasa.
        $this->patchJson("/api/v1/rentals/units/{$this->unit->id}", ['status' => 'disponible'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson("/api/v1/rentals/units/{$this->unit->id}", ['status' => 'mantenimiento'])
            ->assertUnprocessable();
        // Ni moverla de sucursal estando rentada.
        $this->patchJson("/api/v1/rentals/units/{$this->unit->id}", ['warehouse_id' => $this->contry->id])
            ->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');

        $unit = $this->unit->fresh();
        $this->assertSame('rentado', $unit->status);
        $this->assertSame($this->vh->id, $unit->warehouse_id);

        // Editar notas/tarifa de la unidad rentada sí sigue permitido.
        $this->patchJson("/api/v1/rentals/units/{$this->unit->id}", ['condition_notes' => 'Revisada'])
            ->assertOk();
    }

    public function test_unit_cannot_be_marked_rented_without_rental(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $this->patchJson("/api/v1/rentals/units/{$this->unit->id}", ['status' => 'rentado'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('disponible', $this->unit->fresh()->status);
    }

    public function test_cashier_cannot_override_rate_deposit_late_fee_or_periods(): void
    {
        // Token real del cajero: rentals-create sí, rentals-override no.
        Sanctum::actingAs($this->cashier, $this->cashier->getAllPermissions()->pluck('name')->all());

        foreach ([
            ['rate_amount' => 1],
            ['deposit_amount' => 0],
            ['late_fee_per_day' => 0],
            ['periods' => 1, 'due_at' => now()->addDays(10)->toDateTimeString(), 'rate_type' => 'semana'],
        ] as $override) {
            $this->postJson('/api/v1/rentals', array_merge([
                'rental_unit_id' => $this->unit->id,
                'customer_id' => $this->customer->id,
                'starts_at' => now()->toDateTimeString(),
                'due_at' => now()->addDays(3)->toDateTimeString(),
                'rate_type' => 'dia',
            ], $override))->assertUnprocessable();
        }
        $this->assertDatabaseCount('rentals', 0);
        $this->assertSame('disponible', $this->unit->fresh()->status);

        // Sin override, el cajero sí renta a tarifa de la unidad.
        $this->postJson('/api/v1/rentals', [
            'rental_unit_id' => $this->unit->id,
            'customer_id' => $this->customer->id,
            'starts_at' => now()->toDateTimeString(),
            'due_at' => now()->addDays(3)->toDateTimeString(),
            'rate_type' => 'dia',
        ])->assertCreated()->assertJsonPath('data.rent_total', 300);
    }

    public function test_override_with_permission_is_applied_and_audited(): void
    {
        $rental = $this->rentAsAdmin(['rate_amount' => 80, 'deposit_amount' => 500]);

        $this->assertEquals(240, (float) $rental->rent_total);
        $this->assertEquals(500, (float) $rental->deposit_amount);
        $log = AuditLog::where('event', 'rental.override_applied')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertEquals(100, $log->before['rate_amount']);
        $this->assertEquals(80, $log->after['rate_amount']);
    }

    public function test_periods_are_ceil_not_round(): void
    {
        $service = app(RentalService::class);
        $start = Carbon::parse('2026-12-01 10:00:00');

        $this->assertSame(1, $service->periodsFor('semana', $start, $start->copy()->addDays(7)));
        $this->assertSame(2, $service->periodsFor('semana', $start, $start->copy()->addDays(10)));
        $this->assertSame(1, $service->periodsFor('mes', $start, $start->copy()->addMonth()));
        $this->assertSame(2, $service->periodsFor('mes', $start, $start->copy()->addDays(44)));
        // Mes calendario exacto de 31 días sigue siendo 1 periodo.
        $jan = Carbon::parse('2027-01-15 10:00:00');
        $this->assertSame(1, $service->periodsFor('mes', $jan, Carbon::parse('2027-02-15 10:00:00')));

        // Y en la renta creada: 10 días por semana cobran 2 semanas.
        $rental = $this->rentAsAdmin([
            'starts_at' => now()->toDateTimeString(),
            'due_at' => now()->addDays(10)->toDateTimeString(),
            'rate_type' => 'semana',
        ]);
        $this->assertSame(2, $rental->periods);
        $this->assertEquals(1000, (float) $rental->rent_total);
    }

    public function test_cancelling_overdue_rental_deducts_late_fee_from_deposit(): void
    {
        $rental = $this->rentAsAdmin([
            'starts_at' => now()->subDays(5)->toDateTimeString(),
            'due_at' => now()->subDays(2)->toDateTimeString(),
        ]);

        $this->postJson("/api/v1/rentals/{$rental->id}/cancel")->assertOk();

        $rental->refresh();
        $this->assertSame('cancelada', $rental->status);
        $this->assertSame(2, $rental->late_days);
        $this->assertEquals(300, (float) $rental->late_fee);
        $this->assertEquals(700, (float) $rental->deposit_returned); // 1000 - 2×150, no completo
        $this->assertSame('disponible', $this->unit->fresh()->status);
    }

    public function test_cancelling_on_time_rental_returns_full_deposit(): void
    {
        $rental = $this->rentAsAdmin();

        $this->postJson("/api/v1/rentals/{$rental->id}/cancel")->assertOk();

        $rental->refresh();
        $this->assertEquals(0, (float) $rental->late_fee);
        $this->assertEquals(1000, (float) $rental->deposit_returned);
    }
}
