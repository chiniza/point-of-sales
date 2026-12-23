<?php

namespace Tests\Feature\Commissions;

use App\Actions\Receivables\PayReceivableAction;
use App\Data\Receivables\PayReceivableData;
use App\Models\Category;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Receivable;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CommissionReportService;
use App\Services\LoyaltyService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesCommissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_sale_snapshots_seller_rate_and_report_deducts_returns(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $admin->markEmailAsVerified();
        $seller = User::create(['name' => 'Vendedora', 'email' => 'v@tmhc.mx', 'password' => 'secret123', 'commission_rate' => 5]);
        $warehouse = Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);

        $sale = Transaction::create([
            'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-COM-1',
            'cash' => 1160, 'change' => 0, 'discount' => 0, 'grand_total' => 1160, 'tax_total' => 160,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        $this->assertSame($seller->id, $sale->salesperson_id);
        $this->assertEquals(50.0, (float) $sale->commission_amount);

        SalesReturn::create([
            'transaction_id' => $sale->id, 'warehouse_id' => $warehouse->id, 'status' => 'completed',
            'total_return_amount' => 232, 'notes' => 'prueba', 'code' => 'RET-COM-1',
        ]);

        // Reparto 50/50 con % mayoreo menor en una parte
        $other = User::create(['name' => 'Otro', 'email' => 'o@tmhc.mx', 'password' => 'secret123']);
        $this->actingAs($admin)->post(route('reports.commissions.sale', $sale->id), ['splits' => [
            ['user_id' => $seller->id, 'share_percent' => 50, 'commission_rate' => 5],
            ['user_id' => $other->id, 'share_percent' => 50, 'commission_rate' => 1],
        ]])->assertRedirect();
        // Base sin IVA 1000; devolución 232 con IVA = 200 sin IVA; neto 800: 400*5% + 400*1% = 24
        $this->actingAs($admin)
            ->get(route('reports.commissions.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.commissionable', 800)
                ->where('summary.commission', 24));
        // Filtro por vendedor: solo su parte
        $this->actingAs($admin)
            ->get(route('reports.commissions.index', ['seller_id' => $seller->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.commissionable', 400)
                ->where('summary.commission', 20)
                ->has('rows', 1)
                ->has('sales', 1));
    }

    public function test_report_totals_are_exact_sum_of_rounded_lines(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $seller = User::create(['name' => 'Vendedora', 'email' => 'vsum@tmhc.mx', 'password' => 'secret123', 'commission_rate' => 2.5]);
        $warehouse = Warehouse::create(['code' => 'VHS', 'name' => 'Vista Hermosa', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);
        $service = app(CommissionReportService::class);

        // 3 líneas de base $0.10 al 2.5%: cada línea comisiona $0.00
        // redondeada; el total debe ser $0.00 (suma de líneas), no $0.01
        // de sumar 0.0025 sin redondear.
        foreach (range(1, 3) as $i) {
            Transaction::create([
                'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => "INV-COM-SUM-{$i}",
                'cash' => 1, 'change' => 0, 'discount' => 0, 'grand_total' => 1, 'tax_total' => 0,
                'commissionable_base' => 0.10,
                'payment_method' => 'cash', 'payment_status' => 'paid',
            ]);
        }
        $report = $service->report(CommissionReportService::periodFor(now())['key']);
        $lineCommissions = collect($report['sales'])->flatMap(fn ($sale) => collect($sale['splits'])->pluck('commission'));
        $this->assertSame(0.0, round($lineCommissions->sum(), 2));
        $this->assertSame(round($lineCommissions->sum(), 2), $report['summary']['commission']);
        $this->assertSame(0.3, $report['summary']['commissionable']);

        // Reparto con residuo: base $0.05 en 33.33/33.33/33.34, la suma
        // de bases por reparto es exactamente la línea (último absorbe).
        $others = collect(range(1, 2))->map(fn ($i) => User::create([
            'name' => "Socio {$i}", 'email' => "socio{$i}@tmhc.mx", 'password' => 'secret123', 'commission_rate' => 10,
        ]));
        $shared = Transaction::create([
            'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-COM-SUM-4',
            'cash' => 1, 'change' => 0, 'discount' => 0, 'grand_total' => 1, 'tax_total' => 0,
            'commissionable_base' => 0.05,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        $service->updateSale($shared, [
            ['user_id' => $seller->id, 'share_percent' => 33.33, 'commission_rate' => 10],
            ['user_id' => $others[0]->id, 'share_percent' => 33.33, 'commission_rate' => 10],
            ['user_id' => $others[1]->id, 'share_percent' => 33.34, 'commission_rate' => 10],
        ], true);
        $report = $service->report(CommissionReportService::periodFor(now())['key']);
        $sharedSale = collect($report['sales'])->firstWhere('invoice', 'INV-COM-SUM-4');
        $this->assertSame(0.05, round(collect($sharedSale['splits'])->sum('commissionable'), 2));
        $allLineCommissions = collect($report['sales'])->flatMap(fn ($sale) => collect($sale['splits'])->pluck('commission'));
        $this->assertSame(round($allLineCommissions->sum(), 2), $report['summary']['commission']);
        $this->assertSame(
            round(collect($report['rows'])->sum('commission'), 2),
            $report['summary']['commission']
        );
    }

    public function test_zero_tax_product_commissions_on_full_price(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $seller = User::create(['name' => 'Vendedora', 'email' => 'v2@tmhc.mx', 'password' => 'secret123', 'commission_rate' => 2.5]);
        $warehouse = Warehouse::create(['code' => 'CO', 'name' => 'Contry', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);
        $sale = Transaction::create([
            'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-COM-0',
            'cash' => 500, 'change' => 0, 'discount' => 0, 'grand_total' => 500, 'tax_total' => 0,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        $this->assertEquals(12.5, (float) $sale->commission_amount);
    }

    public function test_price_list_commission_rate_wins_and_blank_uses_seller(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $seller = User::create(['name' => 'Vendedora', 'email' => 'vl@tmhc.mx', 'password' => 'secret123', 'commission_rate' => 5]);
        $warehouse = Warehouse::create(['code' => 'VH2', 'name' => 'Vista Hermosa', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);
        $mayoreo = PriceList::create(['name' => 'Mayoreo', 'slug' => 'mayoreo-test', 'customer_scope' => 'all', 'is_active' => true, 'priority' => 1, 'commission_rate' => 1.5]);
        $menudeo = PriceList::create(['name' => 'Menudeo', 'slug' => 'menudeo-test', 'customer_scope' => 'all', 'is_active' => true, 'priority' => 0]);

        $sale = Transaction::create([
            'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-COM-L1',
            'cash' => 1160, 'change' => 0, 'discount' => 0, 'grand_total' => 1160, 'tax_total' => 160,
            'payment_method' => 'cash', 'payment_status' => 'paid', 'price_list_id' => $mayoreo->id,
        ]);
        // Lista manda: base 1000 * 1.5% (snapshot, no 5% del vendedor)
        $this->assertEquals(1.5, (float) $sale->commission_rate);
        $this->assertEquals(15.0, (float) $sale->commission_amount);
        $this->assertEquals(1.5, (float) $sale->commissions()->first()->commission_rate);

        $sale2 = Transaction::create([
            'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-COM-L2',
            'cash' => 1160, 'change' => 0, 'discount' => 0, 'grand_total' => 1160, 'tax_total' => 160,
            'payment_method' => 'cash', 'payment_status' => 'paid', 'price_list_id' => $menudeo->id,
        ]);
        // Lista en blanco: % del vendedor
        $this->assertEquals(5.0, (float) $sale2->commission_rate);
        $this->assertEquals(50.0, (float) $sale2->commission_amount);

        // Cambiar la lista después no altera ventas pasadas (snapshot)
        $mayoreo->update(['commission_rate' => 9]);
        $this->assertEquals(1.5, (float) $sale->fresh()->commission_rate);
    }

    public function test_shared_flag_and_per_sale_rate_via_api(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $seller = User::create(['name' => 'Uno', 'email' => 'uno@tmhc.mx', 'password' => 'secret123', 'commission_rate' => 2.5]);
        $other = User::create(['name' => 'Dos', 'email' => 'dos@tmhc.mx', 'password' => 'secret123', 'commission_rate' => 2.5]);
        $warehouse = Warehouse::create(['code' => 'VH3', 'name' => 'Vista Hermosa', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);
        $sale = Transaction::create([
            'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-COM-S1',
            'cash' => 1000, 'change' => 0, 'discount' => 0, 'grand_total' => 1000, 'tax_total' => 0,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        $this->assertFalse((bool) $sale->commission_is_shared);

        // Reparto sin marcar compartida: rechazado
        \Laravel\Sanctum\Sanctum::actingAs($admin, ['*']);
        $this->postJson(route('api.reports.commissions.sale', $sale->id), [
            'is_shared' => false,
            'splits' => [
                ['user_id' => $seller->id, 'share_percent' => 60, 'commission_rate' => 2],
                ['user_id' => $other->id, 'share_percent' => 40, 'commission_rate' => 2],
            ],
        ])->assertUnprocessable();

        // Marcada compartida con % ajustado por venta
        $this->postJson(route('api.reports.commissions.sale', $sale->id), [
            'is_shared' => true,
            'splits' => [
                ['user_id' => $seller->id, 'share_percent' => 60, 'commission_rate' => 2],
                ['user_id' => $other->id, 'share_percent' => 40, 'commission_rate' => 1],
            ],
        ])->assertOk()->assertJsonPath('data.commission_is_shared', true);
        $sale->refresh();
        $this->assertTrue((bool) $sale->commission_is_shared);
        // 600*2% + 400*1% = 16
        $this->assertEquals(16.0, (float) $sale->commission_amount);
    }
    public function test_discount_and_parcel_shipping_base_without_double_tax_subtraction(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $seller = User::create(['name' => 'Vendedora', 'email' => 'vd@tmhc.mx', 'password' => 'secret123', 'commission_rate' => 5]);
        $warehouse = Warehouse::create(['code' => 'VHD', 'name' => 'Vista Hermosa', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);
        $category = Category::create(['name' => 'Equipo', 'image' => '', 'description' => '']);
        $gravado = Product::create([
            'title' => 'Silla', 'barcode' => 'COM-D1', 'sku' => 'COM-D1', 'image' => '', 'description' => '',
            'buy_price' => 500, 'sell_price' => 1160, 'stock' => 5, 'category_id' => $category->id,
            'tax_type' => 'inclusive', 'tax_rate' => 16, 'sat_objeto_imp' => '02',
        ]);
        $cero = Product::create([
            'title' => 'Medicamento', 'barcode' => 'COM-D2', 'sku' => 'COM-D2', 'image' => '', 'description' => '',
            'buy_price' => 300, 'sell_price' => 500, 'stock' => 5, 'category_id' => $category->id,
            'tax_type' => 'inclusive', 'tax_rate' => 0, 'sat_objeto_imp' => '02',
        ]);

        // $1,160 - $116 descuento + $116 envío paquetería: IVA $144 + $16,
        // base comisionable $900 (antes salía $884 por doble resta).
        $preview = app(LoyaltyService::class)->previewCheckout(
            ['summary' => ['subtotal_after_promo' => 1160], 'items' => [['product_id' => $gravado->id, 'line_total' => 1160]]],
            null,
            ['manual_discount' => 116, 'shipping_cost' => 116],
        );
        $this->assertSame(1160, $preview['summary']['grand_total']);
        $this->assertSame(160, $preview['summary']['tax_total']);
        $this->assertSame(160.0, $preview['summary']['tax_total_exact']);
        $this->assertSame(900.0, $preview['summary']['commissionable_base']);

        // Mercancía 0% + envío: el envío sí lleva IVA 16% y no comisiona.
        $previewCero = app(LoyaltyService::class)->previewCheckout(
            ['summary' => ['subtotal_after_promo' => 500], 'items' => [['product_id' => $cero->id, 'line_total' => 500]]],
            null,
            ['shipping_cost' => 116],
        );
        $this->assertSame(616, $previewCero['summary']['grand_total']);
        $this->assertSame(16, $previewCero['summary']['tax_total']);
        $this->assertSame(500.0, $previewCero['summary']['commissionable_base']);

        $sale = Transaction::create([
            'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-COM-D1',
            'cash' => 1160, 'change' => 0, 'discount' => 116, 'grand_total' => 1160, 'tax_total' => 160, 'tax_rate' => 16,
            'shipping_cost' => 116, 'delivery_shipping_cost' => 116, 'shipping_included_in_total' => true,
            'delivery_type' => 'parcel', 'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        $this->assertSame(900.0, (float) $sale->commissionable_base);
        $this->assertSame(45.0, (float) $sale->commission_amount);
        $this->assertNotNull($sale->paid_at);

        // Venta legacy (sin snapshot, tax_total pre-descuento $176 = $160+$16):
        // la base derivada también es $900, no $884 ni menos.
        DB::table('transactions')->where('id', $sale->id)
            ->update(['commissionable_base' => null, 'tax_total' => 176]);
        $this->assertSame(900.0, $sale->fresh()->commissionableBase());
    }

    public function test_credit_sale_commissions_in_payment_period_and_paid_period_is_closed(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $seller = User::create(['name' => 'Vendedora', 'email' => 'vc@tmhc.mx', 'password' => 'secret123', 'commission_rate' => 5]);
        $warehouse = Warehouse::create(['code' => 'VHC', 'name' => 'Vista Hermosa', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);
        $service = app(CommissionReportService::class);

        // Crédito creado hace 40 días, cobrado hoy: comisiona hoy.
        $credit = Transaction::create([
            'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-COM-C1',
            'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => 1160, 'tax_total' => 160,
            'payment_method' => 'pay_later', 'payment_status' => 'unpaid',
        ]);
        DB::table('transactions')->where('id', $credit->id)
            ->update(['created_at' => now()->subDays(40), 'updated_at' => now()->subDays(40)]);
        $credit->refresh();
        $this->assertNull($credit->paid_at);
        $receivable = Receivable::create([
            'transaction_id' => $credit->id, 'invoice' => $credit->invoice,
            'total' => 1160, 'paid' => 0, 'status' => 'unpaid',
        ]);
        // Cobro real de crédito: el hook del modelo pone paid_at.
        app(PayReceivableAction::class)->record(
            $receivable,
            new PayReceivableData(1160, now()->toDateString(), 'cash'),
            $seller,
            null,
        );
        $this->assertSame(now()->toDateString(), $credit->fresh()->paid_at->toDateString());

        $currentKey = CommissionReportService::periodFor(now())['key'];
        $createdKey = CommissionReportService::periodFor(now()->subDays(40))['key'];
        $this->assertSame(1000.0, $service->report($currentKey)['summary']['commissionable']);
        if ($createdKey !== $currentKey) {
            $this->assertSame(0.0, $service->report($createdKey)['summary']['commissionable']);
        }

        // Periodo ya pagado: el reparto no se puede reescribir.
        $oldDate = now()->subMonthsNoOverflow(2)->day(10);
        $old = Transaction::create([
            'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-COM-C2',
            'cash' => 1160, 'change' => 0, 'discount' => 0, 'grand_total' => 1160, 'tax_total' => 160,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        DB::table('transactions')->where('id', $old->id)
            ->update(['created_at' => $oldDate, 'updated_at' => $oldDate, 'paid_at' => $oldDate]);
        $old->refresh();
        $this->assertSame($oldDate->toDateString(), $old->paid_at->toDateString());
        try {
            $service->updateSale($old, [['user_id' => $seller->id, 'share_percent' => 100, 'commission_rate' => 9]]);
            $this->fail('updateSale debió rechazar un periodo ya pagado');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('ya se pagó', $e->errors()['splits'][0]);
        }

        // Devolución completada hoy de esa venta vieja: no reescribe su
        // periodo; entra como ajuste negativo en el periodo actual.
        SalesReturn::create([
            'transaction_id' => $old->id, 'warehouse_id' => $warehouse->id, 'status' => 'completed',
            'total_return_amount' => 232, 'notes' => 'prueba', 'code' => 'RET-COM-C2',
            'completed_at' => now(),
        ]);
        $oldKey = CommissionReportService::periodFor(Carbon::parse($oldDate))['key'];
        $this->assertSame(1000.0, $service->report($oldKey)['summary']['commissionable']);
        $current = $service->report($currentKey);
        // $1,000 del crédito cobrado hoy - $200 de ajuste por devolución.
        $this->assertSame(800.0, $current['summary']['commissionable']);
        $adjustment = collect($current['sales'])->firstWhere('is_return_adjustment', true);
        $this->assertNotNull($adjustment);
        $this->assertSame(-200.0, $adjustment['net']);
    }

}
