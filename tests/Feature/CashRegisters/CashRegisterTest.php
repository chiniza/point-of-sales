<?php

namespace Tests\Feature\CashRegisters;

use App\Models\CashierShift;
use App\Models\CashRegister;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Services\DocumentSeriesService;
use App\Services\ThermalPrintService;
use App\Services\TicketFormatService;
use App\Support\Checkout\CheckoutContext;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashRegisterTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashierA;

    private User $cashierB;

    private Outlet $vh;

    private Warehouse $warehouse;

    private Warehouse $otherWarehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
        $this->cashierA = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $this->cashierB = User::where('email', 'manager@gmail.com')->firstOrFail();
        $this->actingAs($this->admin);

        $this->vh = Outlet::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'is_active' => true, 'is_sales_enabled' => true]);
        $contry = Outlet::create(['code' => 'CON', 'name' => 'Contry', 'is_active' => true, 'is_sales_enabled' => true]);
        $this->warehouse = Warehouse::create(['outlet_id' => $this->vh->id, 'code' => 'WH-VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true]);
        $this->otherWarehouse = Warehouse::create(['outlet_id' => $contry->id, 'code' => 'WH-CON', 'name' => 'Contry', 'type' => 'branch', 'is_active' => true]);
    }

    private function makeRegister(string $code = 'C1', int $paper = 80, ?Warehouse $warehouse = null): CashRegister
    {
        return CashRegister::create([
            'warehouse_id' => ($warehouse ?? $this->warehouse)->id,
            'outlet_id' => ($warehouse ?? $this->warehouse)->outlet_id,
            'name' => 'Caja '.substr($code, 1),
            'code' => $code,
            'paper_size' => $paper,
            'is_active' => true,
        ]);
    }

    public function test_migration_backfills_caja_1_per_sales_warehouse_idempotently(): void
    {
        $central = Outlet::create(['code' => 'CEN', 'name' => 'Central', 'is_active' => true, 'is_sales_enabled' => false]);
        $centralWarehouse = Warehouse::create(['outlet_id' => $central->id, 'code' => 'WH-CEN', 'name' => 'Central', 'type' => 'main', 'is_active' => true]);
        // Almacén no-venta dentro de una sucursal con ventas (Rentas).
        $rentas = Warehouse::create(['outlet_id' => $this->vh->id, 'code' => 'RVH', 'name' => 'Rentas', 'type' => 'warehouse', 'is_active' => true]);
        Setting::setForOutlet('printer_paper_size', '58mm', $this->vh);

        $migration = require database_path('migrations/2026_12_22_001500_create_cash_registers_and_register_series.php');
        $migration->up();
        $migration->up(); // re-correr no duplica

        $this->assertSame(1, CashRegister::where('warehouse_id', $this->warehouse->id)->count());
        $register = CashRegister::where('warehouse_id', $this->warehouse->id)->first();
        $this->assertSame('Caja 1', $register->name);
        $this->assertSame('C1', $register->code);
        $this->assertSame(58, (int) $register->paper_size, 'Hereda el papel de la sucursal');
        $this->assertSame($this->vh->id, (int) $register->outlet_id);
        $this->assertSame(1, CashRegister::where('warehouse_id', $this->otherWarehouse->id)->count());
        $this->assertSame(0, CashRegister::where('warehouse_id', $centralWarehouse->id)->count(), 'Almacén sin venta no lleva caja');
        $this->assertSame(0, CashRegister::where('warehouse_id', $rentas->id)->count(), 'Rentas es almacén, no sucursal: sin caja');
        $this->assertSame(2, CashRegister::count(), 'Una caja por sucursal, no por almacén');

        // Limpieza 001600: borra la caja Rentas ya creada por el backfill viejo.
        $this->makeRegister('C1', 80, $rentas);
        $cleanup = require database_path('migrations/2026_12_22_001600_remove_cash_registers_from_non_sales_warehouses.php');
        $cleanup->up();
        $this->assertSame(0, CashRegister::where('warehouse_id', $rentas->id)->count());
        $this->assertSame(2, CashRegister::count());

        // Y no se puede crear caja en un almacén no-venta.
        Sanctum::actingAs($this->admin, ['*']);
        $this->postJson('/api/v1/cash-registers', [
            'warehouse_id' => $rentas->id, 'name' => 'Caja Rentas', 'code' => 'CR', 'paper_size' => 80,
        ])->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
    }

    public function test_migration_down_and_up_again(): void
    {
        $migration = require database_path('migrations/2026_12_22_001500_create_cash_registers_and_register_series.php');
        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('cash_registers'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('document_series', 'cash_register_id'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('cashier_shifts', 'cash_register_id'));

        $migration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('cash_registers'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('document_series', 'cash_register_id'));
        // El backfill vuelve a crear la Caja 1 de las sucursales de venta.
        $this->assertSame(1, CashRegister::where('warehouse_id', $this->warehouse->id)->count());
    }

    public function test_api_crud_two_registers_same_branch(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/api/v1/cash-registers', [
            'warehouse_id' => $this->warehouse->id,
            'name' => 'Caja 1', 'code' => 'C1', 'paper_size' => 58,
            'printer_name' => 'EPSON TM-T20', 'printer_mode' => 'usb',
        ])->assertCreated()
            ->assertJsonPath('data.code', 'C1')
            ->assertJsonPath('data.paper_size', 58)
            ->assertJsonPath('data.series.prefix', 'TRX-C1-')
            ->assertJsonPath('data.series.next_folio', 'TRX-C1-000001');

        $second = $this->postJson('/api/v1/cash-registers', [
            'warehouse_id' => $this->warehouse->id,
            'name' => 'Caja 2', 'code' => 'C2', 'paper_size' => '80mm',
            'series_prefix' => 'VH2-', 'series_next_number' => 50,
        ])->assertCreated()
            ->assertJsonPath('data.paper_size', 80)
            ->assertJsonPath('data.series.next_folio', 'VH2-000050')
            ->json('data');

        // Código duplicado en la misma sucursal: rechazado.
        $this->postJson('/api/v1/cash-registers', [
            'warehouse_id' => $this->warehouse->id,
            'name' => 'Otra', 'code' => 'C1', 'paper_size' => 80,
        ])->assertUnprocessable()->assertJsonValidationErrors('code');

        // El mismo código en otra sucursal sí se puede.
        $this->postJson('/api/v1/cash-registers', [
            'warehouse_id' => $this->otherWarehouse->id,
            'name' => 'Caja 1', 'code' => 'C1', 'paper_size' => 80,
        ])->assertCreated();

        $this->getJson('/api/v1/cash-registers?warehouse_id='.$this->warehouse->id)
            ->assertOk()->assertJsonCount(2, 'data');

        $this->putJson('/api/v1/cash-registers/'.$second['id'], [
            'paper_size' => 58, 'printer_mode' => 'network',
            'printer_host' => '192.168.1.50', 'printer_port' => 9100,
        ])->assertOk()
            ->assertJsonPath('data.paper_size', 58)
            ->assertJsonPath('data.printer_host', '192.168.1.50');

        $this->patchJson('/api/v1/cash-registers/'.$second['id'].'/toggle')
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson('/api/v1/cash-registers/'.$second['id'].'/toggle')
            ->assertOk()->assertJsonPath('data.is_active', true);

        // Sin ability de settings no hay CRUD.
        Sanctum::actingAs($this->admin, ['pos-access']);
        $this->getJson('/api/v1/cash-registers')->assertForbidden();
        $this->postJson('/api/v1/cash-registers', [
            'warehouse_id' => $this->warehouse->id, 'name' => 'X', 'code' => 'CX',
        ])->assertForbidden();
    }

    public function test_web_settings_crud(): void
    {
        $this->get(route('settings.cash-registers.index'))->assertOk();

        $this->post(route('settings.cash-registers.store'), [
            'warehouse_id' => $this->warehouse->id,
            'name' => 'Caja 1', 'code' => 'c1', 'paper_size' => 58,
        ])->assertSessionHasNoErrors();

        $register = CashRegister::firstOrFail();
        $this->assertSame('C1', $register->code);

        $this->put(route('settings.cash-registers.update', $register), [
            'warehouse_id' => $this->warehouse->id,
            'name' => 'Caja principal', 'code' => 'C1', 'paper_size' => 80,
            'is_active' => true, 'series_prefix' => 'VH-', 'series_next_number' => 10,
        ])->assertSessionHasNoErrors();
        $this->assertSame('Caja principal', $register->fresh()->name);
        $this->assertSame('VH-000010', app(DocumentSeriesService::class)
            ->allocate('venta', $this->warehouse->id, $register->id));
    }

    public function test_shift_requires_register_when_branch_has_registers(): void
    {
        $this->makeRegister('C1');
        $service = app(CashierShiftService::class);

        try {
            $service->openShift($this->cashierA, $this->cashierA, 0, null, $this->warehouse->id);
            $this->fail('Debió exigir elegir caja');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cash_register_id', $e->errors());
        }

        // Sucursal sin cajas: compatibilidad legada.
        $shift = $service->openShift($this->cashierA, $this->cashierA, 0, null, $this->otherWarehouse->id);
        $this->assertNull($shift->cash_register_id);
    }

    public function test_simultaneous_shifts_in_different_registers_and_conflicts(): void
    {
        $caja1 = $this->makeRegister('C1', 58);
        $caja2 = $this->makeRegister('C2', 80);
        $service = app(CashierShiftService::class);

        $shiftA = $service->openShift($this->cashierA, $this->cashierA, 100, null, $this->warehouse->id, $caja1->id);
        $shiftB = $service->openShift($this->cashierB, $this->cashierB, 200, null, $this->warehouse->id, $caja2->id);
        $this->assertSame($caja1->id, (int) $shiftA->cash_register_id);
        $this->assertSame($caja2->id, (int) $shiftB->cash_register_id);
        $this->assertSame(2, CashierShift::open()->count());

        // El mismo cajero no duplica turno en otra caja.
        try {
            $service->openShift($this->cashierA, $this->cashierA, 0, null, $this->warehouse->id, $caja2->id);
            $this->fail('Debió rechazar segundo turno del cajero');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('opening_cash', $e->errors());
        }

        // Segunda apertura en caja ocupada: rechazada aunque sea otro cajero.
        $service->closeShift($shiftB, $this->cashierB, 200);
        try {
            $service->openShift($this->cashierB, $this->cashierB, 0, null, $this->warehouse->id, $caja1->id);
            $this->fail('Debió rechazar caja ocupada');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cash_register_id', $e->errors());
        }

        // Al cerrar, la caja queda libre para el siguiente turno.
        $service->closeShift($shiftA, $this->cashierA, 100);
        $shiftC = $service->openShift($this->cashierB, $this->cashierB, 0, null, $this->warehouse->id, $caja1->id);
        $this->assertSame($caja1->id, (int) $shiftC->cash_register_id);
    }

    public function test_shift_rejects_register_from_other_branch_or_inactive(): void
    {
        $foreign = $this->makeRegister('C1', 80, $this->otherWarehouse);
        $inactive = $this->makeRegister('C9');
        $inactive->update(['is_active' => false]);
        $service = app(CashierShiftService::class);

        try {
            $service->openShift($this->cashierA, $this->cashierA, 0, null, $this->warehouse->id, $foreign->id);
            $this->fail('Debió rechazar caja de otra sucursal');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cash_register_id', $e->errors());
        }

        try {
            $service->openShift($this->cashierA, $this->cashierA, 0, null, $this->warehouse->id, $inactive->id);
            $this->fail('Debió rechazar caja inactiva');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cash_register_id', $e->errors());
        }
    }

    public function test_open_shift_via_pos_api_with_register(): void
    {
        $caja = $this->makeRegister('C1', 58);
        Sanctum::actingAs($this->admin, ['*']);

        $this->getJson('/api/v1/pos/shift')->assertOk()
            ->assertJsonPath('data.shift', null)
            ->assertJsonPath('data.cash_registers.0.id', $caja->id)
            ->assertJsonPath('data.cash_registers.0.paper_size', 58);

        // Sin caja, con cajas en la sucursal: 422.
        $this->postJson('/api/v1/pos/shift/open', [
            'opening_cash' => 0, 'warehouse_id' => $this->warehouse->id,
        ])->assertUnprocessable();

        $this->postJson('/api/v1/pos/shift/open', [
            'opening_cash' => 500, 'warehouse_id' => $this->warehouse->id,
            'cash_register_id' => $caja->id,
        ])->assertCreated()
            ->assertJsonPath('data.cash_register_id', $caja->id)
            ->assertJsonPath('data.cash_register.paper_size', 58);
    }

    public function test_sale_folios_per_register_series_without_collision(): void
    {
        $caja1 = $this->makeRegister('C1');
        $caja2 = $this->makeRegister('C2');
        $series = app(DocumentSeriesService::class);

        $folios = [
            $series->allocate('venta', $this->warehouse->id, $caja1->id),
            $series->allocate('venta', $this->warehouse->id, $caja2->id),
            $series->allocate('venta', $this->warehouse->id, $caja1->id),
            $series->allocate('venta', $this->warehouse->id, $caja2->id),
            // Sin caja: serie de la sucursal, intacta.
            $series->allocate('venta', $this->warehouse->id),
        ];
        $this->assertSame(
            ['TRX-C1-000001', 'TRX-C2-000001', 'TRX-C1-000002', 'TRX-C2-000002', 'TRX-000001'],
            $folios
        );

        // Otros documentos siguen por sucursal aunque se pase la caja.
        $this->assertSame('REN-000001', $series->allocate('renta', $this->warehouse->id, $caja1->id));

        // La configuración de series edita la de cada caja.
        Sanctum::actingAs($this->admin, ['*']);
        $this->putJson('/api/v1/settings/document-series/'.$this->warehouse->id.'/venta', [
            'prefix' => 'VH-C1-', 'next_number' => 100, 'cash_register_id' => $caja1->id,
        ])->assertOk()->assertJsonPath('data.next_folio', 'VH-C1-000100')
            ->assertJsonPath('data.cash_register_id', $caja1->id);
        $this->assertSame('VH-C1-000100', $series->allocate('venta', $this->warehouse->id, $caja1->id));
        $this->assertSame('TRX-C2-000003', $series->allocate('venta', $this->warehouse->id, $caja2->id));

        $rows = collect($series->listForWarehouses([$this->warehouse]));
        $this->assertNotNull($rows->firstWhere('cash_register_id', $caja2->id));
    }

    public function test_checkout_uses_register_series_and_stamps_transaction(): void
    {
        $caja = $this->makeRegister('C2', 58);
        $category = Category::create(['name' => 'Equipo', 'image' => 'categories/test.jpg', 'description' => 'Test']);
        $product = Product::create([
            'title' => 'Silla de ruedas', 'sku' => 'SKU-'.uniqid(), 'buy_price' => 500,
            'sell_price' => 1000, 'stock' => 10, 'image' => 'products/test.jpg',
            'barcode' => 'BC-'.uniqid(), 'description' => 'Test', 'tax_rate' => 0,
            'category_id' => $category->id,
        ]);
        $this->warehouse->products()->attach($product->id, ['stock' => 10]);

        app(CashierShiftService::class)->openShift(
            $this->admin, $this->admin, 0, null, $this->warehouse->id, $caja->id
        );
        $this->post(route('transactions.addToCart'), [
            'product_id' => $product->id, 'sell_price' => 1000, 'qty' => 1,
        ]);

        $result = app(CheckoutService::class)->execute(new CheckoutContext(
            userId: $this->admin->id, customer: null, voucher: null,
            manualDiscount: 0, shippingCost: 0, requestedRedeemPoints: 0,
            isPayLater: false, dueDate: null, orderType: null, note: null,
            customerNpwp: null, isCashPayment: true, cashAmount: 1000,
            paymentGateway: null, useTenders: false, tenderInput: [],
            outlet: $this->vh, bankAccountId: null,
        ));

        $this->assertSame('TRX-C2-000001', $result->transaction->invoice);
        $this->assertSame($caja->id, (int) $result->transaction->cash_register_id);
    }

    public function test_receipt_paper_comes_from_register(): void
    {
        $caja58 = $this->makeRegister('C1', 58);
        $caja80 = $this->makeRegister('C2', 80);
        // La sucursal está en 80: la caja 58 manda en su venta.
        app(TicketFormatService::class)->saveForOutlet($this->vh, null, ['paper_size' => '80mm']);

        $makeTransaction = function (CashRegister $register, string $invoice) {
            $transaction = new Transaction([
                'invoice' => $invoice, 'warehouse_id' => $this->warehouse->id,
                'cash_register_id' => $register->id, 'grand_total' => 1000,
                'tax_total' => 0, 'payment_method' => 'cash', 'cash' => 1000,
                'order_type' => 'in_store',
            ]);
            $transaction->setRelation('warehouse', $this->warehouse->load('outlet'));
            $transaction->setRelation('cashRegister', $register);
            $transaction->setRelation('details', collect());

            return $transaction;
        };

        $thermal = app(ThermalPrintService::class);
        $text58 = $thermal->generateReceiptText($makeTransaction($caja58, 'TRX-C1-000001'));
        $text80 = $thermal->generateReceiptText($makeTransaction($caja80, 'TRX-C2-000001'));

        $maxLine = fn (string $text) => max(array_map('mb_strlen', explode("\n", $text)));
        $this->assertLessThanOrEqual(32, $maxLine($text58));
        $this->assertSame(48, $maxLine($text80));
        $this->assertStringContainsString('Caja: Caja 1', $text58);
        $this->assertStringContainsString('width:58mm', $thermal->generateReceiptHtml($makeTransaction($caja58, 'TRX-C1-000002')));
        $this->assertStringContainsString('width:80mm', $thermal->generateReceiptHtml($makeTransaction($caja80, 'TRX-C2-000002')));

        $format = app(TicketFormatService::class)->forRegister($this->vh, $caja58);
        $this->assertSame('58mm', $format['paper_size']);
    }

    public function test_register_with_history_cannot_be_deleted_or_moved(): void
    {
        $caja = $this->makeRegister('C1');
        $service = app(CashierShiftService::class);
        $shift = $service->openShift($this->cashierA, $this->cashierA, 0, null, $this->warehouse->id, $caja->id);

        // Con turno abierto no se desactiva.
        Sanctum::actingAs($this->admin, ['*']);
        $this->patchJson('/api/v1/cash-registers/'.$caja->id.'/toggle')->assertUnprocessable();

        $service->closeShift($shift, $this->cashierA, 0);
        $this->deleteJson('/api/v1/cash-registers/'.$caja->id)->assertUnprocessable();
        $this->putJson('/api/v1/cash-registers/'.$caja->id, [
            'warehouse_id' => $this->otherWarehouse->id,
        ])->assertUnprocessable();

        // Sin historial sí se elimina, con su serie.
        $empty = $this->makeRegister('C7');
        app(DocumentSeriesService::class)->ensureSeries('venta', $this->warehouse->id, $empty->id);
        $this->deleteJson('/api/v1/cash-registers/'.$empty->id)->assertNoContent();
        $this->assertDatabaseMissing('cash_registers', ['id' => $empty->id]);
        $this->assertDatabaseMissing('document_series', ['cash_register_id' => $empty->id]);
    }
}
