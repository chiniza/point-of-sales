<?php

namespace Tests\Feature\Features;

use App\Models\PriceList;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PriceListService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Módulos TMHC por flag: encendido por defecto; apagado = rutas 404
 * (web y API) sin borrar datos. Encender revive todo.
 */
class FeatureFlagsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
    }

    public function test_modules_on_by_default_except_restaurant_and_hr(): void
    {
        foreach (['cfdi', 'commissions', 'quotations', 'price_lists', 'seller_targets', 'delivery_intel'] as $flag) {
            $this->assertTrue((bool) config("features.{$flag}"), $flag);
        }
        $this->assertFalse((bool) config('features.restaurant'));
        $this->assertFalse((bool) config('features.hr'));

        $this->actingAs($this->admin)->get(route('cfdi.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('quotations.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('reports.commissions.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('price-lists.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('settings.target'))->assertOk();
    }

    public function test_turning_modules_off_hides_routes_without_deleting_data(): void
    {
        $list = PriceList::create(['name' => 'Mayoreo', 'slug' => 'mayoreo-flag', 'customer_scope' => 'all', 'is_active' => true, 'priority' => 1, 'commission_rate' => 1.5]);

        config([
            'features.cfdi' => false,
            'features.quotations' => false,
            'features.commissions' => false,
            'features.price_lists' => false,
            'features.seller_targets' => false,
        ]);

        $this->actingAs($this->admin)->get(route('cfdi.index'))->assertNotFound();
        $this->actingAs($this->admin)->get(route('autofactura.show'))->assertNotFound();
        $this->actingAs($this->admin)->get(route('quotations.index'))->assertNotFound();
        $this->actingAs($this->admin)->get(route('reports.commissions.index'))->assertNotFound();
        $this->actingAs($this->admin)->get(route('price-lists.index'))->assertNotFound();
        $this->actingAs($this->admin)->get(route('settings.target'))->assertNotFound();

        Sanctum::actingAs($this->admin, ['*']);
        $this->getJson(route('api.cfdi.index'))->assertNotFound();
        $this->getJson(route('api.quotations.index'))->assertNotFound();
        $this->getJson(route('api.reports.commissions.index'))->assertNotFound();
        $this->getJson(route('api.settings.price-lists.index'))->assertNotFound();
        $this->getJson(route('api.settings.target.show'))->assertNotFound();
        $this->getJson(route('api.autofactura.show'))->assertNotFound();

        // Datos dormidos, no borrados; precio cae a base sin lista aplicable.
        $this->assertDatabaseHas('price_lists', ['id' => $list->id]);
        $this->assertNull(app(PriceListService::class)->getApplicablePriceList(null));

        // Encender revive.
        config(['features.price_lists' => true]);
        $this->actingAs($this->admin)->get(route('price-lists.index'))->assertOk();
    }

    public function test_commissions_off_creates_no_snapshot(): void
    {
        config(['features.commissions' => false]);
        $warehouse = Warehouse::create(['code' => 'VH-F', 'name' => 'Vista Hermosa', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);
        $sale = Transaction::create([
            'cashier_id' => $this->admin->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-FLAG-1',
            'cash' => 1000, 'change' => 0, 'discount' => 0, 'grand_total' => 1000, 'tax_total' => 0,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        $this->assertNull($sale->commission_rate);
        $this->assertSame(0, $sale->commissions()->count());
    }
}
