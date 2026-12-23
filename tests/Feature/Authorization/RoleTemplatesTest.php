<?php

namespace Tests\Feature\Authorization;

use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Plantillas de rol TMHC: cajero/vendedor son listas explícitas en
 * RoleSeeder (el seeder las sincroniza, idempotente) y gerente es
 * "todo lo operativo" con exclusiones nombradas. Cajero no paga
 * proveedores ni ve reportes/settings/administración.
 */
class RoleTemplatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    private function permissionsOf(string $role): array
    {
        return Role::findByName($role)->permissions->pluck('name')->sort()->values()->all();
    }

    public function test_cashier_template_is_exact_and_narrow(): void
    {
        $expected = collect(RoleSeeder::CASHIER_PERMISSIONS)->sort()->values()->all();
        $this->assertSame($expected, $this->permissionsOf('cashier'));

        foreach ([
            'payables-access', 'payables-pay', 'reports-access', 'profits-access',
            'commissions-access', 'commissions-update', 'store-settings-access',
            'store-settings-update', 'payment-settings-access', 'payment-settings-update',
            'users-access', 'roles-access', 'permissions-access', 'outlets-access',
            'cfdi-cancel', 'cashier-shifts-force-close', 'products-access',
            'customers-edit', 'customers-delete', 'audit-logs-access',
        ] as $denied) {
            $this->assertNotContains($denied, $expected, "cajero no debe tener {$denied}");
        }
    }

    public function test_seller_template_is_cashier_subset_without_money_or_cfdi_create(): void
    {
        $expected = collect(RoleSeeder::SELLER_PERMISSIONS)->sort()->values()->all();
        $this->assertSame($expected, $this->permissionsOf('seller'));
        $this->assertSame([], array_diff($expected, RoleSeeder::CASHIER_PERMISSIONS));
        foreach (['receivables-pay', 'cfdi-create', 'quotations-convert', 'payables-pay'] as $denied) {
            $this->assertNotContains($denied, $expected, "vendedor no debe tener {$denied}");
        }
    }

    public function test_manager_excludes_admin_and_commissions_super_admin_has_all(): void
    {
        $manager = $this->permissionsOf('manager');
        foreach (['users-access', 'roles-access', 'permissions-access', 'outlets-access',
            'whatsapp-settings-access', 'payment-settings-update', 'webhooks-access',
            'commissions-access', 'commissions-update'] as $denied) {
            $this->assertNotContains($denied, $manager, "gerente no debe tener {$denied}");
        }
        $this->assertContains('store-settings-update', $manager);
        $this->assertContains('payables-pay', $manager);

        $this->assertSame(
            Permission::pluck('name')->sort()->values()->all(),
            $this->permissionsOf('super-admin')
        );
    }

    public function test_reseeding_templates_is_idempotent(): void
    {
        $before = collect(['cashier', 'seller', 'manager', 'super-admin'])
            ->mapWithKeys(fn ($role) => [$role => $this->permissionsOf($role)]);

        $this->seed(RoleSeeder::class);

        foreach ($before as $role => $permissions) {
            $this->assertSame($permissions, $this->permissionsOf($role), $role);
        }
        $this->assertSame(['cashier', 'seller'], array_keys(RoleSeeder::templates()));
    }
}
