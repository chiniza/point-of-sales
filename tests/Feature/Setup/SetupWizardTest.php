<?php

namespace Tests\Feature\Setup;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SetupWizardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    private function validPayload(array $branchOverrides = []): array
    {
        $branch = ['outlet_code' => 'MAL', 'outlet_name' => 'Cabang Malabar', 'warehouse_code' => 'WH-MAL', 'warehouse_name' => 'Gudang Malabar'];
        $branch = array_merge($branch, $branchOverrides);

        return [
            'store_name' => 'Toko Berkah',
            'business_type' => 'retail',
            'categories' => ['General', 'Electrónica'],
            'branch_mode' => 'multi',
            'branches' => [$branch],
            'user_name' => 'Owner',
            'user_email' => 'owner@example.com',
            'password' => 'password123',
        ];
    }

    public function test_root_redirects_to_setup_before_install(): void
    {
        $this->get('/')->assertRedirect(route('setup.index'));
    }

    public function test_root_redirects_to_login_after_install(): void
    {
        Setting::set('app_setup_completed', true);

        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_root_redirects_to_dashboard_when_authenticated(): void
    {
        Setting::set('app_setup_completed', true);

        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertRedirect(route('dashboard'));
    }

    public function test_setup_assets_are_https_behind_tls_proxy(): void
    {
        // Traefik termina el TLS y reenvía HTTP con X-Forwarded-Proto.
        // Si no se confía en el proxy, los assets salen en http:// y el
        // navegador los bloquea por mixed content: /setup en blanco.
        $response = $this->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'pos.example.com',
            'X-Forwarded-Port' => '443',
        ])->get('http://pos.example.com/setup');

        $response->assertOk();
        $response->assertSee('https://pos.example.com/build/', false);
        $response->assertDontSee('http://pos.example.com/build/', false);
    }

    public function test_landing_pages_are_gone(): void
    {
        Setting::set('app_setup_completed', true);

        foreach (['/fitur', '/dokumentasi', '/roadmap', '/kontribusi'] as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    public function test_setup_page_is_accessible_before_install(): void
    {
        $this->get(route('setup.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Setup/Wizard')
                ->where('businessTypes.0', [
                    'key' => 'retail',
                    'categories' => ['general', 'electronics', 'homeSupplies', 'beauty'],
                ])
                ->where('businessTypes.4', [
                    'key' => 'services',
                    'categories' => ['services', 'products', 'packages'],
                ]));
    }

    public function test_setup_page_redirects_after_install(): void
    {
        Setting::set('app_setup_completed', true);

        $this->get(route('setup.index'))->assertRedirect(route('login'));
    }

    public function test_setup_creates_admin_warehouse_and_categories(): void
    {
        $response = $this->post(route('setup.store'), $this->validPayload());

        $response->assertRedirect(route('login'));

        $user = User::where('email', 'owner@example.com')->first();
        $this->assertNotNull($user);
        $this->assertTrue($user->hasRole('super-admin'));
        $warehouse = Warehouse::where('code', 'PRINCIPAL')->where('type', 'main')->firstOrFail();
        $outlet = Outlet::where('code', 'PRINCIPAL')->firstOrFail();
        $this->assertSame($outlet->id, $warehouse->outlet_id);
        $this->assertSame('Toko Berkah', $outlet->name);
        $this->assertSame('Toko Berkah', $warehouse->name);
        $this->assertFalse($outlet->is_sales_enabled);
        $this->assertTrue($user->outlets()->whereKey($outlet->id)->wherePivot('is_default', true)->exists());
        $this->assertSame(
            ['General', 'Electrónica'],
            Category::orderBy('id')->pluck('name')->all(),
        );
        $this->assertSame('Toko Berkah', Setting::get('store_name'));
        $this->assertSame('retail', Setting::get('store_business_type'));
        $this->assertTrue(Setting::getBool('app_setup_completed'));
    }

    public function test_setup_creates_branch_outlet_and_warehouse(): void
    {
        $this->post(route('setup.store'), $this->validPayload())->assertRedirect(route('login'));

        $branchOutlet = Outlet::where('code', 'MAL')->firstOrFail();
        $this->assertTrue($branchOutlet->is_sales_enabled);
        $this->assertTrue($branchOutlet->is_active);

        $branchWarehouse = Warehouse::where('code', 'WH-MAL')->firstOrFail();
        $this->assertSame('branch', $branchWarehouse->type);
        $this->assertSame($branchOutlet->id, $branchWarehouse->outlet_id);
        $this->assertTrue($branchWarehouse->is_active);

        $admin = User::where('email', 'owner@example.com')->firstOrFail();
        $this->assertTrue(
            $admin->outlets()->whereKey($branchOutlet->id)->exists(),
            'admin should be assigned to the new branch outlet',
        );
    }

    public function test_setup_single_mode_creates_outlet_from_store_name(): void
    {
        $payload = $this->validPayload();
        $payload['branch_mode'] = 'single';
        $payload['branches'] = [];

        $this->post(route('setup.store'), $payload)->assertRedirect(route('login'));

        $this->assertSame(1, Outlet::count());
        $this->assertSame(1, Warehouse::count());

        $outlet = Outlet::where('code', 'PRINCIPAL')->firstOrFail();
        $this->assertSame('Toko Berkah', $outlet->name);
        $this->assertTrue($outlet->is_sales_enabled);
        $this->assertTrue($outlet->is_active);

        $warehouse = Warehouse::where('code', 'PRINCIPAL')->firstOrFail();
        $this->assertSame('main', $warehouse->type);
        $this->assertSame($outlet->id, $warehouse->outlet_id);
        $this->assertSame('Almacén Toko Berkah', $warehouse->name);
        $this->assertSame($warehouse->id, (int) Setting::get('setup_warehouse_id'));

        $admin = User::where('email', 'owner@example.com')->firstOrFail();
        $this->assertTrue($admin->outlets()->whereKey($outlet->id)->wherePivot('is_default', true)->exists());

        $this->artisan('outlet:audit', ['--strict' => true])->assertSuccessful();
    }

    public function test_setup_single_mode_after_system_seed_has_only_one_outlet_and_one_warehouse(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, Outlet::count());
        $this->assertSame(0, Warehouse::count());

        $payload = $this->validPayload();
        $payload['branch_mode'] = 'single';
        $payload['branches'] = [];

        $this->post(route('setup.store'), $payload)->assertRedirect(route('login'));

        $this->assertSame(1, Outlet::count());
        $this->assertSame(1, Warehouse::count());
        $this->assertSame('PRINCIPAL', Outlet::sole()->code);
        $this->assertSame('PRINCIPAL', Warehouse::sole()->code);
        $this->assertSame('main', Warehouse::sole()->type);
    }

    public function test_setup_creates_multiple_branches(): void
    {
        $payload = $this->validPayload();
        $payload['branches'] = [
            ['outlet_code' => 'MAL', 'outlet_name' => 'Malabar', 'warehouse_code' => 'WH-MAL', 'warehouse_name' => 'Gudang Malabar'],
            ['outlet_code' => 'TKB', 'outlet_name' => 'Taman Kencana', 'warehouse_code' => 'WH-TKB', 'warehouse_name' => 'Gudang TKB'],
            ['outlet_code' => 'PUT', 'outlet_name' => 'Puter', 'warehouse_code' => 'WH-PUT', 'warehouse_name' => 'Gudang Puter'],
        ];

        $this->post(route('setup.store'), $payload)->assertRedirect(route('login'));

        $this->assertSame(4, Outlet::count());
        $this->assertSame(4, Warehouse::count());
        $this->assertSame(
            [1, 2, 3],
            Warehouse::whereIn('code', ['WH-MAL', 'WH-TKB', 'WH-PUT'])
                ->orderBy('sort_order')
                ->pluck('sort_order')
                ->all(),
        );
    }

    public function test_setup_requires_at_least_one_branch(): void
    {
        $payload = $this->validPayload();
        $payload['branches'] = [];

        $this->post(route('setup.store'), $payload)
            ->assertSessionHasErrors(['branches']);
    }

    public function test_setup_rejects_duplicate_branch_outlet_code(): void
    {
        $payload = $this->validPayload();
        $payload['branches'] = [
            ['outlet_code' => 'MAL', 'outlet_name' => 'Malabar', 'warehouse_code' => 'WH-MAL', 'warehouse_name' => 'Gudang Malabar'],
            ['outlet_code' => 'MAL', 'outlet_name' => 'Malabar 2', 'warehouse_code' => 'WH-MAL2', 'warehouse_name' => 'Gudang Malabar 2'],
        ];

        $this->post(route('setup.store'), $payload)
            ->assertSessionHasErrors(['branches.1.outlet_code']);
    }

    public function test_setup_rejects_reserved_principal_branch_code(): void
    {
        $payload = $this->validPayload();
        $payload['branches'] = [[
            'outlet_code' => 'principal',
            'outlet_name' => 'Cabang Principal',
            'warehouse_code' => 'principal',
            'warehouse_name' => 'Gudang Principal Cabang',
        ]];

        $this->post(route('setup.store'), $payload)
            ->assertSessionHasErrors(['branches.0.outlet_code', 'branches.0.warehouse_code']);
    }

    public function test_setup_requires_unique_email_and_warehouse_code(): void
    {
        User::create([
            'name' => 'Taken',
            'email' => 'owner@example.com',
            'password' => bcrypt('password123'),
        ]);

        $this->post(route('setup.store'), $this->validPayload())
            ->assertSessionHasErrors(['user_email']);
    }

    public function test_setup_rejects_unknown_business_type(): void
    {
        $payload = $this->validPayload();
        $payload['business_type'] = 'crypto';

        $this->post(route('setup.store'), $payload)
            ->assertSessionHasErrors(['business_type']);
    }

    public function test_central_warehouse_is_derived_from_store_name(): void
    {
        // Simulate a stale pre-seeded PRINCIPAL pair from an older DatabaseSeeder.
        $principal = Outlet::create(['code' => 'PRINCIPAL', 'name' => 'Gudang Principal', 'is_active' => true, 'is_sales_enabled' => false]);
        Warehouse::create([
            'outlet_id' => $principal->id,
            'code' => 'PRINCIPAL',
            'name' => 'Gudang Principal',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $payload = $this->validPayload();
        $payload['store_name'] = 'Kopi Rumahan';

        $this->post(route('setup.store'), $payload)->assertRedirect(route('login'));

        $warehouse = Warehouse::where('code', 'PRINCIPAL')->where('type', 'main')->sole();
        $this->assertSame('PRINCIPAL', $warehouse->code);
        // Nama gudang utama mengikuti nama toko, bukan input terpisah.
        $this->assertSame('Kopi Rumahan', $warehouse->name);
        $this->assertSame('Kopi Rumahan', $warehouse->outlet->name);
        $this->assertSame($warehouse->id, (int) Setting::get('setup_warehouse_id'));
    }

    public function test_setup_reuses_existing_central_warehouse_instead_of_duplicating(): void
    {
        // Setup dipanggil ulang (retry) dengan gudang main sudah ada: harus
        // memakai ulang baris itu, bukan inserting PRINCIPAL kedua (code unique).
        $existing = Warehouse::create([
            'outlet_id' => Outlet::where('code', 'PRINCIPAL')->value('id'),
            'code' => 'PRINCIPAL',
            'name' => 'Gudang Lama',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $this->post(route('setup.store'), $this->validPayload())
            ->assertRedirect(route('login'));

        $this->assertSame(1, Warehouse::where('code', 'PRINCIPAL')->count());
        $this->assertSame($existing->id, Warehouse::where('code', 'PRINCIPAL')->value('id'));
        $this->assertSame($existing->id, (int) Setting::get('setup_warehouse_id'));
    }

    public function test_setup_warehouse_id_is_set_after_successful_setup(): void
    {
        $response = $this->post(route('setup.store'), $this->validPayload());
        $response->assertRedirect(route('login'));

        $warehouse = Warehouse::where('code', 'PRINCIPAL')->first();
        $this->assertSame($warehouse->id, (int) Setting::get('setup_warehouse_id'));
    }
}
