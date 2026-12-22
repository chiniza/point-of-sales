<?php

namespace Tests\Feature\Rentals;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Rental;
use App\Models\RentalUnit;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RentalTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $vh;

    private Warehouse $contry;

    private Customer $customer;

    private RentalUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->first();
        $admin->markEmailAsVerified();
        $this->actingAs($admin);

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

    public function test_rental_cycle_with_late_damage_and_cross_branch_return(): void
    {
        $this->post(route('rentals.store'), [
            'rental_unit_id' => $this->unit->id,
            'customer_id' => $this->customer->id,
            'starts_at' => now()->subDays(9)->toDateTimeString(),
            'due_at' => now()->subDays(2)->toDateTimeString(),
            'rate_type' => 'semana',
        ])->assertSessionHasNoErrors();

        $rental = Rental::first();
        $this->assertSame('REN-000001', $rental->folio);
        $this->assertEquals(500, $rental->rent_total); // 7 días = 1 semana
        $this->assertEquals(1500, $rental->total_to_collect); // renta + depósito
        $this->assertSame('vencida', $rental->effective_status);
        $this->assertSame('rentado', $this->unit->fresh()->status);

        // No se puede rentar dos veces la misma unidad.
        $this->post(route('rentals.store'), [
            'rental_unit_id' => $this->unit->id, 'customer_id' => $this->customer->id,
            'due_at' => now()->addDays(3)->toDateTimeString(), 'rate_type' => 'dia',
        ])->assertSessionHasErrors('rental_unit_id');

        // Devolución en Contry, 2 días tarde, daño $200.
        $this->post(route('rentals.return', $rental), [
            'warehouse_return_id' => $this->contry->id,
            'damage_charge' => 200,
            'return_condition' => 'Llanta ponchada',
        ])->assertSessionHasNoErrors();

        $rental->refresh();
        $this->assertSame('devuelta', $rental->status);
        $this->assertEquals(2, $rental->late_days);
        $this->assertEquals(300, $rental->late_fee);
        $this->assertEquals(500, $rental->deposit_returned); // 1000 - 300 - 200
        $unit = $this->unit->fresh();
        $this->assertSame($this->contry->id, $unit->warehouse_id);
        $this->assertSame('mantenimiento', $unit->status); // daño > 0
    }

    public function test_venta_publico_cannot_rent_and_api_works(): void
    {
        $publico = Customer::create(['name' => 'Venta a Público', 'rfc' => 'XAXX010101000']);
        $this->post(route('rentals.store'), [
            'rental_unit_id' => $this->unit->id, 'customer_id' => $publico->id,
            'due_at' => now()->addDays(3)->toDateTimeString(), 'rate_type' => 'dia',
        ])->assertSessionHasErrors('customer_id');

        Sanctum::actingAs(User::where('email', 'arya@gmail.com')->first(), ['*']);
        $this->postJson('/api/v1/rentals', [
            'rental_unit_id' => $this->unit->id, 'customer_id' => $this->customer->id,
            'due_at' => now()->addMonth()->toDateTimeString(), 'rate_type' => 'mes',
        ])->assertCreated()->assertJsonPath('data.rent_total', 1500);
        $this->getJson('/api/v1/rentals/summary')->assertOk()->assertJsonPath('data.rentadas', 1);
    }

    public function test_feature_flag_off_hides_rentals(): void
    {
        config(['features.rentals' => false]);
        $this->get(route('rentals.index'))->assertNotFound();
    }
}
