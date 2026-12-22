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
use App\Services\CheckoutService;
use App\Services\QuotationService;
use App\Support\Checkout\CheckoutContext;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * P0-3/P0-7: la cotización se revalida con lock al cobrar; no hay
 * doble conversión ni descuento editable por query/input.
 */
class QuotationCheckoutGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private User $cashier;

    private User $cashier2;

    private Product $product;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->manager = User::where('email', 'manager@gmail.com')->firstOrFail();
        $this->cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $this->cashier2 = User::where('email', 'barista@gmail.com')->firstOrFail();
        foreach ([$this->admin, $this->manager, $this->cashier, $this->cashier2] as $user) {
            $user->markEmailAsVerified();
        }

        $category = Category::create(['name' => 'Equipo', 'description' => 'x', 'image' => 'c.png']);
        $this->product = Product::create([
            'category_id' => $category->id, 'image' => 'p.png', 'barcode' => 'BRCD-QG1',
            'title' => 'Silla de ruedas', 'description' => 'x', 'buy_price' => 500,
            'sell_price' => 1000, 'stock' => 100, 'tax_rate' => 0, 'is_active' => true,
        ]);
        $this->warehouse = Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
        $this->warehouse->products()->attach($this->product->id, ['stock' => 100]);

        foreach ([$this->admin, $this->manager, $this->cashier, $this->cashier2] as $user) {
            CashierShift::create([
                'user_id' => $user->id, 'opened_by' => $user->id,
                'warehouse_id' => $this->warehouse->id, 'opened_at' => now(),
                'opening_cash' => 500, 'expected_cash' => 500, 'status' => 'open',
            ]);
        }
    }

    private function makeQuotation(User $creator, int $discount = 100, int $qty = 2, int $unitPrice = 800, ?Customer $customer = null, ?int $warehouseId = null): Quotation
    {
        return app(QuotationService::class)->create(
            $creator->id,
            $customer,
            [['product' => $this->product, 'qty' => $qty, 'unit_price' => $unitPrice]],
            now()->addDays(15)->toDateString(),
            null,
            $discount,
            $warehouseId ?? $this->warehouse->id,
        );
    }

    private function context(User $user, ?Customer $customer = null, int $discount = 0, int $cash = 100000): CheckoutContext
    {
        return new CheckoutContext(
            userId: $user->id,
            customer: $customer,
            voucher: null,
            manualDiscount: $discount,
            shippingCost: 0,
            requestedRedeemPoints: 0,
            isPayLater: false,
            dueDate: null,
            orderType: null,
            note: null,
            customerNpwp: null,
            isCashPayment: true,
            cashAmount: $cash,
            paymentGateway: null,
            useTenders: false,
            tenderInput: [],
            outlet: null,
            bankAccountId: null,
        );
    }

    private function pivotStock(): int
    {
        return (int) $this->warehouse->products()->where('product_id', $this->product->id)->first()->pivot->stock;
    }

    public function test_no_doble_conversion_y_descuento_no_editable_por_input(): void
    {
        // 2 x 800 - 100 de descuento cotizado = 1500.
        $q = $this->makeQuotation($this->admin);
        app(QuotationService::class)->convertToCart($this->cashier, $q);
        // Segundo cajero también la carga (hold/reconvertir): cargar
        // no reserva, cobrar sí.
        app(QuotationService::class)->convertToCart($this->cashier2, $q);

        // Input con descuento inflado (query editable): se ignora,
        // cobra el descuento de la cotización.
        $result = app(CheckoutService::class)->execute(
            $this->context($this->cashier, discount: 9999, cash: 1500)
        );
        $this->assertSame(1500, (int) $result->transaction->grand_total);
        $this->assertSame(100, (int) $result->transaction->discount);
        $this->assertSame('convertida', $q->fresh()->status);
        $this->assertSame(98, $this->pivotStock());

        // El segundo cobro de la misma cotización se rechaza entero.
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier2, cash: 1500));
            $this->fail('La segunda conversión debió rechazarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertSame(1, Transaction::count());
        $this->assertSame(98, $this->pivotStock());
    }

    public function test_descuento_cotizado_se_aplica_aunque_input_venga_en_cero(): void
    {
        $q = $this->makeQuotation($this->admin);
        app(QuotationService::class)->convertToCart($this->cashier, $q);

        $result = app(CheckoutService::class)->execute(
            $this->context($this->cashier, discount: 0, cash: 1500)
        );

        $this->assertSame(1500, (int) $result->transaction->grand_total);
        $this->assertSame(100, (int) $result->transaction->discount);
    }

    public function test_vencida_despues_de_cargar_no_se_cobra(): void
    {
        $q = $this->makeQuotation($this->admin);
        app(QuotationService::class)->convertToCart($this->cashier, $q);
        $q->update(['valid_until' => today()->subDay()]);

        $this->expectException(ValidationException::class);
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, cash: 1500));
        } finally {
            $this->assertSame(0, Transaction::count());
            $this->assertSame('borrador', $q->fresh()->status);
            $this->assertSame(100, $this->pivotStock());
        }
    }

    public function test_subir_qty_en_carrito_no_conserva_precio_cotizado(): void
    {
        $q = $this->makeQuotation($this->admin, qty: 1);
        app(QuotationService::class)->convertToCart($this->cashier, $q);
        Cart::where('cashier_id', $this->cashier->id)->update(['qty' => 3]);

        $this->expectException(ValidationException::class);
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, cash: 100000));
        } finally {
            $this->assertSame(0, Transaction::count());
            $this->assertSame(100, $this->pivotStock());
        }
    }

    public function test_editar_cotizacion_cargada_invalida_el_cobro(): void
    {
        $q = $this->makeQuotation($this->admin, qty: 1);
        app(QuotationService::class)->convertToCart($this->cashier, $q);

        app(QuotationService::class)->update(
            $q,
            null,
            [['product' => $this->product, 'qty' => 5, 'unit_price' => 800]],
            now()->addDays(15)->toDateString(),
            null,
            100,
        );

        $this->expectException(ValidationException::class);
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, cash: 100000));
        } finally {
            $this->assertSame(0, Transaction::count());
        }
    }

    public function test_cliente_distinto_al_cotizado_no_se_cobra(): void
    {
        $customer = Customer::create(['name' => 'Cliente A', 'no_telp' => '8111111111', 'address' => 'Mty', 'rfc' => 'AAA010101AAA']);
        $other = Customer::create(['name' => 'Cliente B', 'no_telp' => '8122222222', 'address' => 'Mty', 'rfc' => 'BBB010101BBB']);
        $q = $this->makeQuotation($this->admin, customer: $customer);
        app(QuotationService::class)->convertToCart($this->cashier, $q);

        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, customer: $other, cash: 1500));
            $this->fail('Cliente distinto debió rechazarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quotation', $e->errors());
        }
        $this->assertSame(0, Transaction::count());

        // Con el cliente cotizado sí cobra.
        $result = app(CheckoutService::class)->execute(
            $this->context($this->cashier, customer: $customer, cash: 1500)
        );
        $this->assertSame(1500, (int) $result->transaction->grand_total);
    }

    public function test_productos_ajenos_en_el_carrito_no_se_cobran_con_la_cotizacion(): void
    {
        $q = $this->makeQuotation($this->admin);
        app(QuotationService::class)->convertToCart($this->cashier, $q);
        Cart::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id, 'qty' => 1, 'price' => 1000,
            'conversion_factor' => 1,
        ]);

        $this->expectException(ValidationException::class);
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, cash: 100000));
        } finally {
            $this->assertSame(0, Transaction::count());
        }
    }

    public function test_borrar_cotizacion_cargada_no_deja_precio_huerfano(): void
    {
        $q = $this->makeQuotation($this->admin);
        app(QuotationService::class)->convertToCart($this->cashier, $q);
        app(QuotationService::class)->delete($q);

        // El FK deja quotation_id en null pero price_override queda.
        $this->assertDatabaseHas('carts', ['cashier_id' => $this->cashier->id, 'quotation_id' => null, 'price_override' => 800]);

        $this->expectException(ValidationException::class);
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, cash: 1500));
        } finally {
            $this->assertSame(0, Transaction::count());
            $this->assertSame(100, $this->pivotStock());
        }
    }

    public function test_cotizacion_de_otra_sucursal_no_se_cobra_aqui(): void
    {
        $otherWarehouse = Warehouse::create(['code' => 'CT', 'name' => 'Contry', 'type' => 'branch', 'is_active' => true, 'sort_order' => 1]);
        $q = $this->makeQuotation($this->admin, warehouseId: $otherWarehouse->id);
        app(QuotationService::class)->convertToCart($this->cashier, $q);

        $this->expectException(ValidationException::class);
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, cash: 1500));
        } finally {
            $this->assertSame(0, Transaction::count());
        }
    }

    public function test_descuento_grande_de_cotizacion_de_cajero_requiere_aprobador(): void
    {
        // 50% de descuento creado por cajero: al cobrar se bloquea.
        $q = $this->makeQuotation($this->cashier, discount: 500, qty: 1, unitPrice: 1000);
        app(QuotationService::class)->convertToCart($this->cashier, $q);

        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, cash: 500));
            $this->fail('Descuento de 50% sin aprobador debió rechazarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('discount', $e->errors());
        }
        $this->assertSame(0, Transaction::count());
        $this->assertSame('borrador', $q->fresh()->status);
    }

    public function test_descuento_grande_creado_por_gerente_lo_cobra_el_cajero(): void
    {
        // Aprobación previa: la cotizó un gerente (discounts-approve).
        $q = $this->makeQuotation($this->manager, discount: 500, qty: 1, unitPrice: 1000);
        app(QuotationService::class)->convertToCart($this->cashier, $q);

        $result = app(CheckoutService::class)->execute($this->context($this->cashier, cash: 500));

        $this->assertSame(500, (int) $result->transaction->grand_total);
        $this->assertSame('approved', $result->transaction->discount_approval_status);
        $this->assertSame($this->manager->id, (int) $result->transaction->discount_approved_by);
        $this->assertFalse($result->needsDiscountApproval);
    }
}
