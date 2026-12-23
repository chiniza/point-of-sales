<?php

namespace Tests\Feature\Loyalty;

use App\Models\Cart;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Canje de cupón por código tecleado en el POS: el servidor valida
 * dueño, vigencia, uso y compra mínima contra el carrito y devuelve
 * el motivo exacto cuando no aplica.
 */
class PosVoucherCodeTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['transactions-access', 'cashier-shifts-access', 'cashier-shifts-open', 'cashier-shifts-close'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $this->cashier = User::factory()->create();
        $this->cashier->givePermissionTo(['transactions-access', 'cashier-shifts-access', 'cashier-shifts-open', 'cashier-shifts-close']);
        $this->cashier->markEmailAsVerified();

        CashierShift::create([
            'user_id' => $this->cashier->id,
            'opened_by' => $this->cashier->id,
            'opened_at' => now(),
            'opening_cash' => 1000,
            'expected_cash' => 1000,
            'status' => 'open',
        ]);

        $category = Category::create(['name' => 'Cat', 'description' => 'x', 'image' => 'c.png']);
        $product = Product::create([
            'category_id' => $category->id,
            'image' => 'p.png',
            'barcode' => 'BRCD-'.Str::upper(Str::random(10)),
            'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'title' => 'Producto',
            'description' => 'x',
            'buy_price' => 500,
            'sell_price' => 1000,
            'stock' => 25,
            'tax_rate' => 0,
        ]);

        $this->customer = Customer::create(['name' => 'Cliente Cupón', 'no_telp' => '8112345678']);

        Cart::create([
            'cashier_id' => $this->cashier->id,
            'product_id' => $product->id,
            'qty' => 1,
            'price' => $product->sell_price,
        ]);
    }

    private function voucher(array $overrides = []): CustomerVoucher
    {
        return CustomerVoucher::create(array_merge([
            'customer_id' => $this->customer->id,
            'code' => 'CUPON10',
            'name' => 'Diez por ciento',
            'discount_type' => CustomerVoucher::TYPE_PERCENTAGE,
            'discount_value' => 10,
            'minimum_order' => 500,
            'is_active' => true,
        ], $overrides));
    }

    private function validate(array $payload)
    {
        return $this->actingAs($this->cashier)
            ->postJson(route('transactions.voucher-validate'), $payload);
    }

    public function test_valid_code_returns_voucher_and_discount(): void
    {
        $voucher = $this->voucher();

        $this->validate(['code' => 'cupon10', 'customer_id' => $this->customer->id])
            ->assertOk()
            ->assertJsonPath('data.voucher.id', $voucher->id)
            ->assertJsonPath('data.discount', 100);
    }

    public function test_unknown_and_used_codes_are_rejected_with_reason(): void
    {
        $this->validate(['code' => 'NOEXISTE', 'customer_id' => $this->customer->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Cupón no encontrado: revisa el código.');

        $this->voucher(['is_used' => true, 'used_at' => now()]);
        $this->validate(['code' => 'CUPON10', 'customer_id' => $this->customer->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este cupón ya fue canjeado.');
    }

    public function test_code_of_another_customer_and_without_customer_are_rejected(): void
    {
        $this->voucher();
        $other = Customer::create(['name' => 'Otro', 'no_telp' => '8112345679']);

        $this->validate(['code' => 'CUPON10', 'customer_id' => $other->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este cupón pertenece a otro cliente.');

        $this->validate(['code' => 'CUPON10'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Selecciona primero al cliente dueño del cupón.');
    }

    public function test_expired_and_minimum_order_are_rejected(): void
    {
        $this->voucher(['expires_at' => now()->subDay()]);
        $this->validate(['code' => 'CUPON10', 'customer_id' => $this->customer->id])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Este cupón venció el '.now()->subDay()->format('d/m/Y').'.']);

        CustomerVoucher::query()->update(['expires_at' => null, 'minimum_order' => 5000]);
        $this->validate(['code' => 'CUPON10', 'customer_id' => $this->customer->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Compra mínima de $5,000 para este cupón; el carrito va en $1,000.');
    }
}
