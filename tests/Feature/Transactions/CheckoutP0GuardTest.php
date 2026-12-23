<?php

namespace Tests\Feature\Transactions;

use App\Models\Cart;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CheckoutService;
use App\Services\PricingService;
use App\Support\Checkout\CheckoutContext;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * P0-4 (pivot ausente = 0), P0-7 (tope de descuento manual antes de
 * cobrar) y P0-8 (precio multi-unidad / qty fraccionaria).
 */
class CheckoutP0GuardTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $cashier;

    private Category $category;

    private Warehouse $warehouse;

    private Warehouse $otherWarehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->manager = User::where('email', 'manager@gmail.com')->firstOrFail();
        $this->cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $this->manager->markEmailAsVerified();
        $this->cashier->markEmailAsVerified();

        $this->category = Category::create(['name' => 'Equipo', 'description' => 'x', 'image' => 'c.png']);
        $this->warehouse = Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
        $this->otherWarehouse = Warehouse::create(['code' => 'CT', 'name' => 'Contry', 'type' => 'branch', 'is_active' => true, 'sort_order' => 1]);

        foreach ([$this->manager, $this->cashier] as $user) {
            CashierShift::create([
                'user_id' => $user->id, 'opened_by' => $user->id,
                'warehouse_id' => $this->warehouse->id, 'opened_at' => now(),
                'opening_cash' => 500, 'expected_cash' => 500, 'status' => 'open',
            ]);
        }
    }

    private static int $seq = 0;

    private function makeProduct(array $overrides = [], ?int $pivotStock = 100): Product
    {
        self::$seq++;
        $product = Product::create(array_merge([
            'category_id' => $this->category->id, 'image' => 'p.png',
            'barcode' => 'BRCD-P0-'.self::$seq, 'sku' => 'SKU-P0-'.self::$seq,
            'title' => 'Producto P0 '.self::$seq, 'description' => 'x',
            'buy_price' => 500, 'sell_price' => 1000, 'stock' => 100,
            'tax_rate' => 0, 'is_active' => true,
        ], $overrides));
        if ($pivotStock !== null) {
            $this->warehouse->products()->attach($product->id, ['stock' => $pivotStock]);
        }

        return $product;
    }

    private function addCart(User $user, Product $product, array $overrides = []): Cart
    {
        return Cart::create(array_merge([
            'cashier_id' => $user->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $product->id,
            'qty' => 1,
            'price' => 1000,
            'conversion_factor' => 1,
        ], $overrides));
    }

    private function context(User $user, int $discount = 0, int $cash = 1000000, ?string $discountReason = 'Cliente frecuente'): CheckoutContext
    {
        return new CheckoutContext(
            userId: $user->id,
            customer: null,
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
            discountReason: $discountReason,
        );
    }

    // ---- P0-4: pivot ausente = 0 ----

    public function test_sucursal_sin_pivot_no_vende_stock_de_la_otra(): void
    {
        // Stock solo en Contry; el turno es de Vista Hermosa sin pivot.
        $product = $this->makeProduct(['stock' => 50], pivotStock: null);
        $this->otherWarehouse->products()->attach($product->id, ['stock' => 50]);
        $this->addCart($this->cashier, $product);

        try {
            app(CheckoutService::class)->execute($this->context($this->cashier));
            $this->fail('Sin pivot en la sucursal debió rechazarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('stock', $e->errors());
            $this->assertStringContainsString('Disponible: 0', $e->errors()['stock'][0]);
        }
        $this->assertSame(0, Transaction::count());
        $this->assertSame(50, (int) $product->fresh()->stock);
        $this->assertSame(50, (int) $this->otherWarehouse->products()->where('product_id', $product->id)->first()->pivot->stock);
    }

    public function test_componente_compuesto_sin_pivot_no_vende_stock_global(): void
    {
        $component = $this->makeProduct(['stock' => 50], pivotStock: null);
        $this->otherWarehouse->products()->attach($component->id, ['stock' => 50]);
        $composite = $this->makeProduct(['is_composite' => true, 'sell_price' => 2000, 'stock' => 0], pivotStock: null);
        $composite->components()->attach($component->id, ['qty' => 1]);
        $this->addCart($this->cashier, $composite, ['price' => 2000]);

        $this->expectException(ValidationException::class);
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier));
        } finally {
            $this->assertSame(0, Transaction::count());
            $this->assertSame(50, (int) $component->fresh()->stock);
        }
    }

    // ---- P0-7: tope de descuento manual ----

    public function test_cajero_no_puede_descontar_mas_del_10_porciento_default(): void
    {
        $product = $this->makeProduct();
        $this->addCart($this->cashier, $product, ['qty' => 10, 'price' => 10000]);

        // 100% de descuento: antes cobraba $0 sin aprobación.
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, discount: 10000, cash: 0));
            $this->fail('Descuento de 100% por cajero debió rechazarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('discount', $e->errors());
        }
        $this->assertSame(0, Transaction::count());

        // Exactamente 10% sí pasa sin aprobación.
        $result = app(CheckoutService::class)->execute($this->context($this->cashier, discount: 1000, cash: 9000));
        $this->assertSame(9000, (int) $result->transaction->grand_total);
        $this->assertFalse($result->needsDiscountApproval);
        $this->assertNull($result->transaction->discount_approval_status);
    }

    public function test_gerente_si_puede_descontar_arriba_del_tope_y_queda_registrado(): void
    {
        $product = $this->makeProduct();
        $this->addCart($this->manager, $product, ['qty' => 10, 'price' => 10000]);

        $result = app(CheckoutService::class)->execute($this->context($this->manager, discount: 5000, cash: 5000));

        $this->assertSame(5000, (int) $result->transaction->grand_total);
        $this->assertSame('approved', $result->transaction->discount_approval_status);
        $this->assertSame($this->manager->id, (int) $result->transaction->discount_approved_by);
        $this->assertNotNull($result->transaction->discount_approved_at);
        // Nunca pendiente de aprobación después de cobrar.
        $this->assertFalse($result->needsDiscountApproval);
    }

    public function test_configuracion_existente_manda_sobre_el_default(): void
    {
        // Tope por monto configurado: $500 sin aprobación (el % queda
        // apagado, no se suma el default de 10%).
        Setting::set('discount_approval_threshold', '500');
        Setting::set('discount_approval_percent_threshold', '0');

        $product = $this->makeProduct();
        $this->addCart($this->cashier, $product, ['qty' => 10, 'price' => 10000]);

        // $600 = 6% (dentro del default) pero arriba del monto config.
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, discount: 600, cash: 9400));
            $this->fail('Descuento arriba del monto configurado debió rechazarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('discount', $e->errors());
        }

        $result = app(CheckoutService::class)->execute($this->context($this->cashier, discount: 500, cash: 9500));
        $this->assertSame(9500, (int) $result->transaction->grand_total);
    }

    public function test_descuento_sin_motivo_se_rechaza_y_con_motivo_queda_guardado(): void
    {
        $product = $this->makeProduct();
        $this->addCart($this->cashier, $product, ['qty' => 10, 'price' => 10000]);

        // Dentro del tope (10%) pero sin motivo: no cobra.
        foreach ([null, '', '  ', 'ok'] as $reason) {
            try {
                app(CheckoutService::class)->execute($this->context($this->cashier, discount: 1000, cash: 9000, discountReason: $reason));
                $this->fail('Descuento sin motivo válido debió rechazarse.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('discount_reason', $e->errors());
            }
        }
        $this->assertSame(0, Transaction::count());

        $result = app(CheckoutService::class)->execute($this->context($this->cashier, discount: 1000, cash: 9000, discountReason: '  Precio acordado por volumen  '));
        $this->assertSame('Precio acordado por volumen', $result->transaction->discount_reason);
        $this->assertNull($result->transaction->discount_approval_status);
    }

    public function test_ni_gerente_puede_llevar_total_a_cero_ni_exceder_subtotal(): void
    {
        $product = $this->makeProduct();
        $this->addCart($this->manager, $product, ['qty' => 10, 'price' => 10000]);

        // 100% (total $0) y > subtotal: rechazados aun con autorización.
        foreach ([10000, 15000] as $discount) {
            try {
                app(CheckoutService::class)->execute($this->context($this->manager, discount: $discount, cash: 0));
                $this->fail("Descuento de {$discount} debió rechazarse aun siendo gerente.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('discount', $e->errors());
            }
        }
        $this->assertSame(0, Transaction::count());

        // Arriba del tope pero dejando $1: gerente sí, queda aprobado.
        $result = app(CheckoutService::class)->execute($this->context($this->manager, discount: 9999, cash: 1));
        $this->assertSame(1, (int) $result->transaction->grand_total);
        $this->assertSame('approved', $result->transaction->discount_approval_status);
        $this->assertSame('Cliente frecuente', $result->transaction->discount_reason);
    }

    // ---- P0-8: multi-unidad y fracciones ----

    public function test_caja_x12_cobra_proporcional_y_descuenta_12(): void
    {
        $product = $this->makeProduct();
        $box = Unit::create(['code' => 'BOX-P0', 'name' => 'Caja', 'symbol' => 'cj']);
        // Sin precio propio de caja (0): proporcional al precio de lista.
        $product->units()->attach($box->id, ['is_base' => false, 'conversion_factor' => 12, 'buy_price' => 6000, 'sell_price' => 0]);
        $this->addCart($this->cashier, $product, [
            'unit_id' => $box->id, 'conversion_factor' => 12, 'qty' => 1, 'price' => 1000,
        ]);

        $result = app(CheckoutService::class)->execute($this->context($this->cashier, cash: 12000));

        $this->assertSame(12000, (int) $result->transaction->grand_total);
        $detail = $result->transaction->details()->firstOrFail();
        $this->assertSame(12000, (int) $detail->unit_price);
        $this->assertSame(88, (int) $this->warehouse->products()->where('product_id', $product->id)->first()->pivot->stock);
    }

    public function test_caja_con_precio_configurado_cobra_ese_precio(): void
    {
        $product = $this->makeProduct();
        $box = Unit::create(['code' => 'BOX-P0B', 'name' => 'Caja', 'symbol' => 'cj']);
        $product->units()->attach($box->id, ['is_base' => false, 'conversion_factor' => 12, 'buy_price' => 6000, 'sell_price' => 11000]);
        $this->addCart($this->cashier, $product, [
            'unit_id' => $box->id, 'conversion_factor' => 12, 'qty' => 2, 'price' => 22000,
        ]);

        $result = app(CheckoutService::class)->execute($this->context($this->cashier, cash: 22000));

        $this->assertSame(22000, (int) $result->transaction->grand_total);
        $this->assertSame(76, (int) $this->warehouse->products()->where('product_id', $product->id)->first()->pivot->stock);
    }

    public function test_qty_fraccionaria_se_rechaza_al_cobrar(): void
    {
        $product = $this->makeProduct();
        $cart = $this->addCart($this->cashier, $product, ['qty' => 0.5, 'price' => 500]);

        // El preview prorratea (no muestra $0)...
        $preview = app(PricingService::class)->previewCart([$cart->fresh(['product'])], null);
        $this->assertSame(500, (int) $preview['summary']['subtotal_after_promo']);

        // ...pero cobrar se rechaza: qty/stock son enteros en el modelo.
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, cash: 500));
            $this->fail('Qty 0.5 debió rechazarse al cobrar.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('qty', $e->errors());
        }
        $this->assertSame(0, Transaction::count());
        $this->assertSame(100, (int) $this->warehouse->products()->where('product_id', $product->id)->first()->pivot->stock);
    }

    public function test_qty_1_9_no_cobra_1_descontando_2(): void
    {
        $product = $this->makeProduct();
        $this->addCart($this->cashier, $product, ['qty' => 1.9, 'price' => 1900]);

        $this->expectException(ValidationException::class);
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, cash: 1900));
        } finally {
            $this->assertSame(0, Transaction::count());
            $this->assertSame(100, (int) $this->warehouse->products()->where('product_id', $product->id)->first()->pivot->stock);
        }
    }

    public function test_conversion_editada_en_carrito_se_rechaza(): void
    {
        $product = $this->makeProduct();
        $box = Unit::create(['code' => 'BOX-P0C', 'name' => 'Caja', 'symbol' => 'cj']);
        $product->units()->attach($box->id, ['is_base' => false, 'conversion_factor' => 12, 'buy_price' => 6000, 'sell_price' => 11000]);
        // Caja x12 pero con conversión 1 en el carrito: pagaría pieza.
        $this->addCart($this->cashier, $product, [
            'unit_id' => $box->id, 'conversion_factor' => 1, 'qty' => 1, 'price' => 1000,
        ]);

        $this->expectException(ValidationException::class);
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, cash: 11000));
        } finally {
            $this->assertSame(0, Transaction::count());
        }
    }

    public function test_conversion_que_no_da_piezas_enteras_se_rechaza(): void
    {
        $product = $this->makeProduct();
        $half = Unit::create(['code' => 'HALF-P0', 'name' => 'Media caja', 'symbol' => 'mc']);
        $product->units()->attach($half->id, ['is_base' => false, 'conversion_factor' => 0.5, 'buy_price' => 250, 'sell_price' => 600]);
        $this->addCart($this->cashier, $product, [
            'unit_id' => $half->id, 'conversion_factor' => 0.5, 'qty' => 1, 'price' => 600,
        ]);

        $this->expectException(ValidationException::class);
        try {
            app(CheckoutService::class)->execute($this->context($this->cashier, cash: 600));
        } finally {
            $this->assertSame(0, Transaction::count());
        }
    }
}
