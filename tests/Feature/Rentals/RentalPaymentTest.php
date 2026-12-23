<?php

namespace Tests\Feature\Rentals;

use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Rental;
use App\Models\RentalUnit;
use App\Models\ShiftCashMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\RentalService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Cobro de renta con método capturado: efectivo postea al turno de la
 * sucursal, tarjeta/transferencia cobran la CxC sin tocar caja, y
 * pay_later deja el saldo en CxC. Al devolver se liquida igual
 * (cobro de mora/daño o regreso de depósito).
 */
class RentalPaymentTest extends TestCase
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
            'daily_rate' => 100, 'weekly_rate' => 500.25, 'monthly_rate' => 1500,
            'deposit_amount' => 1000.50, 'late_fee_per_day' => 150,
        ]);
    }

    private function openShift(Warehouse $warehouse): CashierShift
    {
        return CashierShift::create([
            'user_id' => $this->admin->id,
            'warehouse_id' => $warehouse->id,
            'opened_by' => $this->admin->id,
            'opened_at' => now(),
            'opening_cash' => 1000,
            'expected_cash' => 1000,
            'status' => 'open',
        ]);
    }

    private function createRental(array $overrides = []): Rental
    {
        return app(RentalService::class)->create(array_merge([
            'rental_unit_id' => $this->unit->id,
            'customer_id' => $this->customer->id,
            'starts_at' => now()->toDateTimeString(),
            'due_at' => now()->addDays(7)->toDateTimeString(),
            'rate_type' => 'semana',
        ], $overrides), $this->admin->id);
    }

    public function test_cash_rental_collects_receivable_and_posts_to_shift_with_cents(): void
    {
        $shift = $this->openShift($this->vh);

        $rental = $this->createRental(['payment_method' => 'cash']);

        // 500.25 renta + 1000.50 depósito.
        $this->assertEquals(1500.75, $rental->receivable->paid);
        $this->assertSame('paid', $rental->receivable->status->value);
        $this->assertDatabaseHas('receivable_payments', [
            'receivable_id' => $rental->receivable_id, 'method' => 'cash', 'amount' => 1500.75,
        ]);
        $movement = ShiftCashMovement::where('cashier_shift_id', $shift->id)->sole();
        $this->assertSame('in', $movement->type);
        $this->assertEquals(1500.75, $movement->amount);

        $summary = app(CashierShiftService::class)->calculateSummary($shift);
        $this->assertEquals(1500.75, $summary['cash_in_total']);
        $this->assertEquals(2500.75, $summary['expected_cash']);
    }

    public function test_cash_rental_without_open_shift_is_rejected_and_nothing_is_created(): void
    {
        try {
            $this->createRental(['payment_method' => 'cash']);
            $this->fail('Debió rechazar efectivo sin turno abierto.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment_method', $e->errors());
        }

        $this->assertSame(0, Rental::count());
        $this->assertSame('disponible', $this->unit->fresh()->status);
    }

    public function test_pay_later_and_card_paths(): void
    {
        $rental = $this->createRental(['payment_method' => 'pay_later']);
        $this->assertEquals(0, $rental->receivable->paid);
        $this->assertSame(0, ShiftCashMovement::count());
        $this->assertSame(0, $rental->receivable->payments()->count());

        app(RentalService::class)->cancel($rental);

        $rental = $this->createRental(['payment_method' => 'card']);
        $this->assertEquals(1500.75, $rental->receivable->paid);
        $this->assertSame(0, ShiftCashMovement::count());
    }

    public function test_return_refunds_deposit_in_cash_from_receiving_branch_shift(): void
    {
        $shift = $this->openShift($this->vh);
        $rental = $this->createRental(['payment_method' => 'cash']);

        $returned = app(RentalService::class)->returnRental($rental, [
            'warehouse_return_id' => $this->vh->id,
            'damage_charge' => 0,
            'payment_method' => 'cash',
        ], $this->admin->id);

        $this->assertEquals(-1000.50, $returned->settlement_amount);
        $receivable = $returned->receivable;
        $this->assertEquals(500.25, $receivable->total);
        $this->assertEquals(500.25, $receivable->paid);
        $this->assertSame('paid', $receivable->status->value);
        $this->assertDatabaseHas('shift_cash_movements', [
            'cashier_shift_id' => $shift->id, 'type' => 'out', 'amount' => 1000.50,
        ]);
    }

    public function test_return_collects_late_and_damage_balance_in_cash(): void
    {
        $shift = $this->openShift($this->vh);
        $rental = $this->createRental([
            'payment_method' => 'pay_later',
            'starts_at' => now()->subDays(9)->toDateTimeString(),
            'due_at' => now()->subDays(2)->toDateTimeString(),
        ]);

        $returned = app(RentalService::class)->returnRental($rental, [
            'warehouse_return_id' => $this->vh->id,
            'damage_charge' => 200,
            'payment_method' => 'cash',
        ], $this->admin->id);

        // Total final: 500.25 + 2 días x 150 + 200 daño = 1000.25, nada pagado.
        $this->assertEquals(1000.25, $returned->settlement_amount);
        $this->assertEquals(1000.25, $returned->receivable->paid);
        $this->assertSame('paid', $returned->receivable->status->value);
        $this->assertDatabaseHas('shift_cash_movements', [
            'cashier_shift_id' => $shift->id, 'type' => 'in', 'amount' => 1000.25,
        ]);
    }

    public function test_return_cash_in_other_branch_than_shift_is_rejected(): void
    {
        $this->openShift($this->vh);
        $rental = $this->createRental(['payment_method' => 'cash']);

        try {
            app(RentalService::class)->returnRental($rental, [
                'warehouse_return_id' => $this->contry->id,
                'payment_method' => 'cash',
            ], $this->admin->id);
            $this->fail('Debió rechazar efectivo en sucursal distinta al turno.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment_method', $e->errors());
        }

        $this->assertSame('activa', $rental->fresh()->status);
    }
}
