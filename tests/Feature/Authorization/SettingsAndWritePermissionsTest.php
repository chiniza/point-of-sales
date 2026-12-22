<?php

namespace Tests\Feature\Authorization;

use App\Models\AuditLog;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\SalesReturn;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Rules\ValidSalesperson;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * P0-6: settings tienda/marca/impresora/lealtad/metas/courier exigen
 * store-settings-* (no dashboard-access, que el cajero tiene), y la API
 * de escritura no cuelga del permiso de lectura.
 */
class SettingsAndWritePermissionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->manager = User::where('email', 'manager@gmail.com')->firstOrFail();
        $this->cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        foreach ([$this->admin, $this->manager, $this->cashier] as $user) {
            $user->markEmailAsVerified();
        }
    }

    /** Abilities que llevaría un token real de ese usuario. */
    private function abilitiesOf(User $user): array
    {
        return $user->getAllPermissions()->pluck('name')->all();
    }

    public function test_new_permissions_go_to_manager_and_super_admin_not_cashier(): void
    {
        foreach (['store-settings-access', 'store-settings-update', 'suppliers-create', 'suppliers-update', 'suppliers-delete', 'rentals-override'] as $permission) {
            $this->assertTrue($this->admin->can($permission), "super-admin sin {$permission}");
            $this->assertTrue($this->manager->can($permission), "manager sin {$permission}");
            $this->assertFalse($this->cashier->can($permission), "cashier con {$permission}");
        }
        // El cajero conserva su lectura de proveedores y su dashboard.
        $this->assertTrue($this->cashier->can('dashboard-access'));
        $this->assertTrue($this->cashier->can('suppliers-access'));
    }

    public function test_cashier_cannot_open_or_save_store_settings_web(): void
    {
        foreach (['settings.target', 'settings.store', 'settings.printer', 'settings.loyalty', 'settings.courier'] as $route) {
            $this->actingAs($this->cashier)->get(route($route))->assertForbidden();
        }
        $this->actingAs($this->cashier)
            ->post(route('settings.store.update'), ['store_name' => 'Hack', 'store_address' => 'X'])
            ->assertForbidden();
        $this->actingAs($this->cashier)
            ->post(route('settings.target.update'), ['targets' => [['id' => $this->cashier->id, 'monthly_sales_target' => 1]]])
            ->assertForbidden();
        $this->actingAs($this->cashier)
            ->post(route('settings.printer.update'), ['printer_paper_size' => '80mm', 'printer_mode' => 'usb'])
            ->assertForbidden();
        $this->actingAs($this->cashier)
            ->post(route('settings.courier.update'), ['courier_name' => 'X', 'courier_default_fee' => 1])
            ->assertForbidden();
    }

    public function test_manager_can_open_store_settings_web_and_target_change_is_audited(): void
    {
        foreach (['settings.target', 'settings.store', 'settings.printer', 'settings.loyalty', 'settings.courier'] as $route) {
            $this->actingAs($this->manager)->get(route($route))->assertOk();
        }

        $this->actingAs($this->manager)
            ->post(route('settings.target.update'), ['targets' => [['id' => $this->cashier->id, 'monthly_sales_target' => 123456]]])
            ->assertSessionHasNoErrors();
        $this->assertEquals(123456, (float) $this->cashier->fresh()->monthly_sales_target);
        $this->assertTrue(AuditLog::where('event', 'seller_target.updated')->where('user_id', $this->manager->id)->exists());
    }

    public function test_cashier_token_cannot_read_or_write_store_settings_api(): void
    {
        Sanctum::actingAs($this->cashier, $this->abilitiesOf($this->cashier));

        $this->getJson('/api/v1/settings/store')->assertForbidden();
        $this->getJson('/api/v1/settings/target')->assertForbidden();
        $this->getJson('/api/v1/settings/printer')->assertForbidden();
        $this->getJson('/api/v1/settings/loyalty')->assertForbidden();
        $this->postJson('/api/v1/settings/store', ['store_name' => 'Hack', 'store_address' => 'X'])->assertForbidden();
        $this->postJson('/api/v1/settings/target', ['monthly_sales_target' => 1])->assertForbidden();
        $this->postJson('/api/v1/settings/printer', ['printer_paper_size' => '80mm', 'printer_mode' => 'usb'])->assertForbidden();
    }

    public function test_manager_token_can_use_store_settings_api(): void
    {
        Sanctum::actingAs($this->manager, $this->abilitiesOf($this->manager));

        $this->getJson('/api/v1/settings/store')->assertOk();
        $this->postJson('/api/v1/settings/target', ['targets' => [['id' => $this->cashier->id, 'monthly_sales_target' => 999]]])
            ->assertOk();
        $this->assertTrue(AuditLog::where('event', 'seller_target.updated')->where('user_id', $this->manager->id)->exists());
    }

    public function test_api_writes_are_not_under_read_permission(): void
    {
        $reader = User::factory()->create();
        $reader->markEmailAsVerified();
        foreach (['dashboard-access', 'transactions-access', 'sales-returns-access', 'stock-transfers-access', 'suppliers-access'] as $permission) {
            $reader->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        Sanctum::actingAs($reader, $this->abilitiesOf($reader));

        // Lectura sí.
        $this->getJson('/api/v1/suppliers')->assertOk();
        $this->getJson('/api/v1/sales-returns')->assertOk();
        $this->getJson('/api/v1/stock-transfers')->assertOk();

        // Escritura no: confirmar pago, devoluciones, traspasos, proveedores.
        $transaction = Transaction::create([
            'cashier_id' => $reader->id, 'invoice' => 'INV-P06', 'cash' => 100, 'change' => 0,
            'discount' => 0, 'grand_total' => 100, 'payment_method' => 'bank_transfer',
            'payment_status' => 'pending',
        ]);
        $supplier = Supplier::create(['name' => 'Proveedor P06']);
        $salesReturn = SalesReturn::create([
            'code' => 'SR-P06', 'transaction_id' => $transaction->id, 'cashier_id' => $reader->id,
        ]);

        $this->postJson("/api/v1/transactions/{$transaction->id}/confirm-payment")->assertForbidden();
        $this->postJson('/api/v1/sales-returns', [])->assertForbidden();
        $this->putJson("/api/v1/sales-returns/{$salesReturn->id}", [])->assertForbidden();
        $this->postJson("/api/v1/sales-returns/{$salesReturn->id}/complete")->assertForbidden();
        $this->postJson('/api/v1/stock-transfers', [])->assertForbidden();
        $this->postJson('/api/v1/suppliers', ['name' => 'Otro'])->assertForbidden();
        $this->putJson("/api/v1/suppliers/{$supplier->id}", ['name' => 'Cambiado'])->assertForbidden();
        $this->deleteJson("/api/v1/suppliers/{$supplier->id}")->assertForbidden();

        // Y en web proveedores tampoco se escribe con solo lectura.
        $this->actingAs($reader)->post(route('suppliers.store'), ['name' => 'Otro'])->assertForbidden();
        $this->actingAs($reader)->delete(route('suppliers.destroy', $supplier))->assertForbidden();
    }

    public function test_salesperson_must_be_seller_of_the_branch(): void
    {
        $vh = Outlet::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'is_active' => true, 'is_sales_enabled' => true]);
        $contry = Outlet::create(['code' => 'CT', 'name' => 'Contry', 'is_active' => true, 'is_sales_enabled' => true]);
        $warehouse = Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'branch', 'outlet_id' => $vh->id, 'is_active' => true]);

        $sellerVh = User::factory()->create();
        $sellerVh->assignRole('cashier');
        $sellerVh->outlets()->attach($vh->id, ['is_default' => true]);

        $sellerContry = User::factory()->create();
        $sellerContry->assignRole('cashier');
        $sellerContry->outlets()->attach($contry->id, ['is_default' => true]);

        // Usuario sin pos-access: no es vendedor aunque sea de la sucursal.
        $notSeller = User::factory()->create();
        $notSeller->givePermissionTo(Permission::findOrCreate('dashboard-access', 'web'));
        $notSeller->outlets()->attach($vh->id, ['is_default' => true]);

        $this->cashier->outlets()->attach($vh->id, ['is_default' => true]);
        CashierShift::create([
            'user_id' => $this->cashier->id, 'opened_by' => $this->cashier->id,
            'warehouse_id' => $warehouse->id, 'opened_at' => now(),
            'opening_cash' => 0, 'expected_cash' => 0, 'status' => 'open',
        ]);
        $this->actingAs($this->cashier);

        $check = fn ($id) => Validator::make(
            ['salesperson_id' => $id],
            ['salesperson_id' => ['nullable', 'integer', 'exists:users,id', new ValidSalesperson]]
        )->passes();

        $this->assertTrue($check($sellerVh->id), 'vendedor de la sucursal rechazado');
        $this->assertTrue($check($this->admin->id), 'super-admin rechazado');
        $this->assertTrue($check(null));
        $this->assertFalse($check($sellerContry->id), 'vendedor de otra sucursal aceptado');
        $this->assertFalse($check($notSeller->id), 'usuario no vendedor aceptado');
        $this->assertFalse($check(999999), 'usuario inexistente aceptado');
    }
}
