<?php

namespace Tests\Feature\Commissions;

use App\Models\PriceList;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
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
}
