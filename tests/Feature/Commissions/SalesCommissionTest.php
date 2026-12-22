<?php

namespace Tests\Feature\Commissions;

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
}
