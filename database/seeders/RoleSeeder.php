<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleSeeder extends Seeder
{
    /**
     * Plantillas de rol TMHC: la lista explícita es el contrato. El
     * seeder sincroniza estos roles a la plantilla en cada corrida
     * (idempotente); un rol personalizado con otro nombre no se toca.
     * Cajero: vende/cobra en su sucursal. Sin cuentas por pagar (dinero
     * que sale a proveedores lo paga gerente/super-admin), sin reportes
     * ni utilidad, sin settings, sin usuarios/roles, sin cancelar CFDI.
     */
    public const CASHIER_PERMISSIONS = [
        'dashboard-access',
        'transactions-access',
        'pos-access',
        'cashier-shifts-access',
        'cashier-shifts-open',
        'cashier-shifts-close',
        'customers-access',
        'customers-create',
        'receivables-access',
        'receivables-pay',
        'suppliers-access',
        'cfdi-access',
        'cfdi-create',
        'quotations-access',
        'quotations-create',
        'quotations-update',
        'quotations-convert',
        'rentals-access',
        'rentals-create',
        'rentals-update',
    ];

    /**
     * Vendedor: como cajero pero sin cobrar crédito, sin facturar CFDI
     * (solo consulta) y sin convertir cotización a venta.
     */
    public const SELLER_PERMISSIONS = [
        'dashboard-access',
        'transactions-access',
        'pos-access',
        'cashier-shifts-access',
        'cashier-shifts-open',
        'cashier-shifts-close',
        'customers-access',
        'customers-create',
        'receivables-access',
        'cfdi-access',
        'quotations-access',
        'quotations-create',
        'quotations-update',
    ];

    /** Gerente: todo lo operativo salvo administración y secretos. */
    public const MANAGER_EXCLUDED_PATTERNS = [
        'users-%', 'roles-%', 'permissions-%', 'outlets-%',
        'whatsapp-settings-%', 'payment-settings-update', 'webhooks-%',
        'commissions-%',
    ];

    /** @return array<string, list<string>> plantilla => permisos (gerente/super-admin se derivan) */
    public static function templates(): array
    {
        return [
            'cashier' => self::CASHIER_PERMISSIONS,
            'seller' => self::SELLER_PERMISSIONS,
        ];
    }

    /**
     * Ejecuta la siembra de la base de datos.
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->normalizeLegacyPermissionRole();

        $this->createRoleWithPermissions('users-access', '%users%');
        $this->createRoleWithPermissions('roles-access', '%roles%');
        $this->createRoleWithPermissions('permissions-access', '%permissions%');
        $this->createRoleWithPermissions('categories-access', '%categories%');
        $this->createRoleWithPermissions('products-access', '%products%');
        $this->createRoleWithPermissions('pricing-rules-access', '%pricing-rules%');
        $this->createRoleWithPermissions('customers-access', '%customers%');
        $this->createRoleWithPermissions('customer-vouchers-access', '%customer-vouchers%');
        $this->createRoleWithPermissions('customer-segments-access', '%customer-segments%');
        $this->createRoleWithPermissions('crm-campaigns-access', '%crm-campaigns%');
        $this->createRoleWithPermissions('crm-reminders-access', '%crm-reminders%');
        $this->createRoleWithPermissions('transactions-access', '%transactions%');
        $this->createRoleWithPermissions('transactions-confirm-payment', 'transactions-confirm-payment');
        $this->createRoleWithPermissions('receivables-access', '%receivables%');
        $this->createRoleWithPermissions('payables-access', '%payables%');
        $this->createRoleWithPermissions('suppliers-access', '%suppliers%');
        $this->createRoleWithPermissions('reports-access', '%reports%');
        $this->createRoleWithPermissions('profits-access', '%profits%');
        $this->createRoleWithPermissions('payment-settings-access', '%payment-settings%');
        $this->createRoleWithPermissions('store-settings-access', '%store-settings%');
        $this->createRoleWithPermissions('payment-settings-update', 'payment-settings-update');
        $this->createRoleWithPermissions('stock-opnames-access', '%stock-opnames%');
        $this->createRoleWithPermissions('stock-mutations-access', '%stock-mutations%');
        $this->createRoleWithPermissions('sales-returns-access', '%sales-returns%');
        $this->createRoleWithPermissions('cashier-shifts-access', '%cashier-shifts%');
        $this->createRoleWithPermissions('audit-logs-access', '%audit-logs%');
        $this->createRoleWithPermissions('purchase-orders-access', '%purchase-orders%');
        $this->createRoleWithPermissions('goods-receivings-access', '%goods-receivings%');
        $this->createRoleWithPermissions('supplier-returns-access', '%supplier-returns%');
        $this->createRoleWithPermissions('stock-transfers-access', '%stock-transfers%');
        $this->createRoleWithPermissions('products-import', '%products-import%');
        $this->createRoleWithPermissions('products-export', '%products-export%');
        $this->createRoleWithPermissions('customers-import', '%customers-import%');
        $this->createRoleWithPermissions('customers-export', '%customers-export%');
        $this->createRoleWithPermissions('discounts-approve', 'discounts-approve');
        $this->createRoleWithPermissions('price-lists-access', '%price-lists%');
        $this->createRoleWithPermissions('warehouses-access', '%warehouses%');
        $this->createRoleWithPermissions('units-access', '%units%');
        $this->createRoleWithPermissions('webhooks-access', '%webhooks%');



        $superAdminRole = Role::firstOrCreate(['name' => 'super-admin']);
        $superAdminRole->syncPermissions(Permission::all());

        // Roles plantilla (cajero también es el del registro público).
        foreach (self::templates() as $name => $permissions) {
            Role::firstOrCreate(['name' => $name])
                ->syncPermissions(Permission::whereIn('name', $permissions)->get());
        }

        $this->createManagerRole();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Gerente: alcance operativo completo en las sucursales asignadas, pero
     * sin administración de usuarios/roles/permisos/sucursales ni secretos
     * de la pasarela de pago.
     */
    private function createManagerRole(): void
    {
        $managerRole = Role::firstOrCreate(['name' => 'manager']);

        $excluded = Permission::where(function ($query) {
            foreach (self::MANAGER_EXCLUDED_PATTERNS as $pattern) {
                $query->orWhere('name', 'like', $pattern);
            }
        })->pluck('id');

        $managerRole->syncPermissions(Permission::whereNotIn('id', $excluded)->get());
    }

    private function normalizeLegacyPermissionRole(): void
    {
        $legacyRole = Role::where('name', 'permission-access')->first();

        if (! $legacyRole) {
            return;
        }

        $finalRole = Role::firstOrCreate([
            'name' => 'permissions-access',
            'guard_name' => $legacyRole->guard_name,
        ]);

        if (DB::getSchemaBuilder()->hasTable('model_has_roles')) {
            DB::table('model_has_roles')
                ->where('role_id', $legacyRole->id)
                ->update(['role_id' => $finalRole->id]);
        }

        if (DB::getSchemaBuilder()->hasTable('role_has_permissions')) {
            DB::table('role_has_permissions')
                ->where('role_id', $legacyRole->id)
                ->update(['role_id' => $finalRole->id]);
        }

        $legacyRole->delete();
    }

    private function createRoleWithPermissions($roleName, $permissionNamePattern)
    {
        $permissions = Permission::where('name', $roleName)->get(); // *-access nunca entrega todo el módulo
        $role = Role::firstOrCreate(['name' => $roleName]);
        $role->syncPermissions($permissions);
    }
}
