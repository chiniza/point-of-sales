<?php

namespace Tests\Feature\Quotations;

use App\Models\Cart;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuotationCreditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
        $category = Category::create(['name' => 'Equipo', 'description' => 'x', 'image' => 'c.png']);
        $this->product = Product::create([
            'category_id' => $category->id, 'image' => 'p.png', 'barcode' => 'BRCD-Q1',
            'title' => 'Silla de ruedas', 'description' => 'x', 'buy_price' => 500,
            'sell_price' => 1160, 'stock' => 10, 'tax_rate' => 16,
        ]);
        $this->warehouse = Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
        $this->warehouse->products()->attach($this->product->id, ['stock' => 10]);
        CashierShift::create([
            'user_id' => $this->admin->id, 'opened_by' => $this->admin->id,
            'warehouse_id' => $this->warehouse->id, 'opened_at' => now(),
            'opening_cash' => 500, 'expected_cash' => 500, 'status' => 'open',
        ]);
    }

    public function test_quotation_created_with_tax_breakdown_and_converts_to_pos_cart(): void
    {
        $customer = Customer::create(['name' => 'Cliente Registrado', 'no_telp' => '8112345678', 'address' => 'Monterrey', 'rfc' => 'XAXX010101001']);
        $this->actingAs($this->admin)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'valid_until' => now()->addDays(15)->toDateString(),
            'items' => [['product_id' => $this->product->id, 'qty' => 2]],
        ])->assertRedirect();
        $q = Quotation::firstOrFail();
        $this->assertSame(2320, (int) $q->total);
        $this->assertSame(320, (int) $q->tax_total);
        $this->assertSame('borrador', $q->status);

        $this->actingAs($this->admin)->patch(route('quotations.status', $q->id), ['status' => 'aceptada'])->assertRedirect();
        $this->actingAs($this->admin)->post(route('quotations.convert', $q->id))
            ->assertRedirect(route('transactions.index', ['customer_id' => $customer->id, 'quotation' => $q->folio]));
        // Cargar al POS no convierte todavía: queda convertida al cobrar.
        $this->assertSame('aceptada', $q->fresh()->status);
        $this->assertDatabaseHas('carts', [
            'cashier_id' => $this->admin->id, 'product_id' => $this->product->id, 'qty' => 2,
            'quotation_id' => $q->id, 'price_override' => 1160,
        ]);

        $this->actingAs($this->admin)->post(route('transactions.store'), [
            'customer_id' => $customer->id, 'cash' => 2320, 'grand_total' => 2320,
        ])->assertRedirect();
        $q->refresh();
        $this->assertSame('convertida', $q->status);
        $this->assertNotNull($q->converted_transaction_id);
        $this->assertSame(2320, (int) Transaction::findOrFail($q->converted_transaction_id)->grand_total);
    }

    public function test_credit_blocked_for_venta_publico_and_allowed_for_registered(): void
    {
        $vp = Customer::create(['name' => 'Venta a Público', 'no_telp' => '8112345678', 'address' => 'Monterrey', 'rfc' => 'XAXX010101000']);
        Cart::create(['cashier_id' => $this->admin->id, 'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id, 'qty' => 1, 'price' => 1160]);
        $this->from(route('transactions.index'))->actingAs($this->admin)
            ->post(route('transactions.store'), [
                'customer_id' => $vp->id, 'pay_later' => '1',
                'due_date' => now()->addDays(7)->toDateString(), 'grand_total' => 1160,
            ])->assertSessionHasErrors('customer_id');
        $this->assertDatabaseCount('transactions', 0);

        $registered = Customer::create(['name' => 'Registrado', 'no_telp' => '8112345678', 'address' => 'Monterrey', 'rfc' => 'ABC010101AAA', 'credit_limit' => 5000]);
        $this->from(route('transactions.index'))->actingAs($this->admin)
            ->post(route('transactions.store'), [
                'customer_id' => $registered->id, 'pay_later' => '1',
                'due_date' => now()->addDays(7)->toDateString(), 'grand_total' => 1160,
            ])->assertRedirect();
        $this->assertSame(1, Transaction::count());
        $this->assertDatabaseHas('receivables', ['customer_id' => $registered->id, 'total' => 1160]);
    }

    public function test_credit_limit_is_enforced(): void
    {
        $registered = Customer::create(['name' => 'Limitado', 'no_telp' => '8112345678', 'address' => 'Monterrey', 'rfc' => 'ABC010101AAB', 'credit_limit' => 1000]);
        Cart::create(['cashier_id' => $this->admin->id, 'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id, 'qty' => 1, 'price' => 1160]);
        $this->from(route('transactions.index'))->actingAs($this->admin)
            ->post(route('transactions.store'), [
                'customer_id' => $registered->id, 'pay_later' => '1',
                'due_date' => now()->addDays(7)->toDateString(), 'grand_total' => 1160,
            ])->assertSessionHasErrors('customer_id');
        $this->assertDatabaseCount('transactions', 0);
    }
}
