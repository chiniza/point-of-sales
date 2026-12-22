<?php

namespace Tests\Feature\Rentals;

use App\Actions\Receivables\PayReceivableAction;
use App\Data\Receivables\PayReceivableData;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Receivable;
use App\Models\RentalUnit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ReceivableService;
use App\Services\RentalService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P0-9 residual: la renta nace con cuenta por cobrar (renta + depósito)
 * en su sucursal, el cobro se registra con el flujo de receivables y al
 * devolver/cancelar el total final se ajusta contra lo pagado.
 */
class RentalReceivableTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $vh;

    private Warehouse $contry;

    private Customer $customer;

    private RentalUnit $unit;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();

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

    private function createRental(array $overrides = [])
    {
        return app(RentalService::class)->create(array_merge([
            'rental_unit_id' => $this->unit->id,
            'customer_id' => $this->customer->id,
            'starts_at' => now()->toDateTimeString(),
            'due_at' => now()->addDays(7)->toDateTimeString(),
            'rate_type' => 'semana',
        ], $overrides), $this->admin->id);
    }

    private function pay(Receivable $receivable, float $amount): void
    {
        app(PayReceivableAction::class)->record(
            $receivable,
            PayReceivableData::fromArray([
                'amount' => $amount,
                'method' => 'cash',
                'paid_at' => now()->toDateString(),
            ]),
            $this->admin,
            null,
        );
    }

    public function test_rental_creates_receivable_for_rent_plus_deposit_in_its_branch(): void
    {
        $rental = $this->createRental();

        $this->assertNotNull($rental->receivable_id);
        $receivable = $rental->receivable;
        $this->assertSame($this->customer->id, $receivable->customer_id);
        $this->assertNull($receivable->transaction_id);
        $this->assertSame($this->vh->id, (int) $receivable->warehouse_id);
        $this->assertSame($rental->folio, $receivable->invoice);
        $this->assertEquals(1500, $receivable->total); // 500 renta + 1000 depósito
        $this->assertEquals(0, $receivable->paid);
        $this->assertSame('unpaid', $receivable->status->value ?? $receivable->status);

        // Scope por sucursal: visible en Vista Hermosa, no en Contry.
        $service = app(ReceivableService::class);
        $this->assertSame(1, $service->scopeQuery(Receivable::query(), collect([$this->vh->id]))->count());
        $this->assertSame(0, $service->scopeQuery(Receivable::query(), collect([$this->contry->id]))->count());
    }

    public function test_return_adjusts_receivable_to_rent_late_and_damage_against_deposit_paid(): void
    {
        $rental = $this->createRental([
            'starts_at' => now()->subDays(9)->toDateTimeString(),
            'due_at' => now()->subDays(2)->toDateTimeString(),
        ]);
        // Cobro completo al entregar: renta + depósito.
        $this->pay($rental->receivable, 1500);
        $this->assertSame('paid', $rental->receivable->fresh()->status->value);

        $rental = app(RentalService::class)->returnRental($rental, [
            'warehouse_return_id' => $this->contry->id,
            'damage_charge' => 200,
        ]);

        // 2 días tarde ($300) + daño ($200): total final 500+300+200.
        $receivable = $rental->receivable->fresh();
        $this->assertEquals(1000, $receivable->total);
        $this->assertEquals(1500, $receivable->paid);
        $this->assertEquals(0, $receivable->remaining);
        $this->assertSame('paid', $receivable->status->value);
        // Excedente pagado = depósito a regresar.
        $this->assertEquals(500, $rental->deposit_returned);
        $this->assertEquals($rental->deposit_returned, $receivable->paid - $receivable->total);
    }

    public function test_return_with_unpaid_rental_leaves_final_balance_due(): void
    {
        $rental = $this->createRental([
            'starts_at' => now()->subDays(9)->toDateTimeString(),
            'due_at' => now()->subDays(2)->toDateTimeString(),
        ]);

        $rental = app(RentalService::class)->returnRental($rental, ['damage_charge' => 200]);

        $receivable = $rental->receivable->fresh();
        $this->assertEquals(1000, $receivable->total);
        $this->assertEquals(0, $receivable->paid);
        $this->assertEquals(1000, $receivable->remaining);
    }

    public function test_cancel_only_keeps_late_fee_as_receivable_total(): void
    {
        $rental = $this->createRental([
            'starts_at' => now()->subDays(9)->toDateTimeString(),
            'due_at' => now()->subDays(2)->toDateTimeString(),
        ]);
        $this->pay($rental->receivable, 1500);

        $rental = app(RentalService::class)->cancel($rental);

        $receivable = $rental->receivable->fresh();
        $this->assertEquals(300, $receivable->total); // solo mora
        $this->assertEquals(1500, $receivable->paid);
        $this->assertSame('paid', $receivable->status->value);
        $this->assertEquals(700, $rental->deposit_returned);
    }
}
