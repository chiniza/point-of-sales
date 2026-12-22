<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    /**
     * Ejecuta la siembra de la base de datos.
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $create = fn ($name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);

        // permisos del panel
        $create('dashboard-access');

        // permisos de usuarios
        $create('users-access');
        $create('users-create');
        $create('users-update');
        $create('users-delete');

        // permisos de roles
        $create('roles-access');
        $create('roles-create');
        $create('roles-update');
        $create('roles-delete');

        // permisos de permisos
        $create('permissions-access');
        $create('permissions-create');
        $create('permissions-update');
        $create('permissions-delete');

        // permisos de categorías
        $create('categories-access');
        $create('categories-create');
        $create('categories-edit');
        $create('categories-delete');

        // permisos de productos
        $create('products-access');
        $create('products-create');
        $create('products-edit');
        $create('products-delete');
        $create('pricing-rules-access');
        $create('pricing-rules-create');
        $create('pricing-rules-update');
        $create('pricing-rules-delete');

        // permisos de clientes
        $create('customers-access');
        $create('customers-create');
        $create('customers-edit');
        $create('customers-delete');
        $create('customer-vouchers-access');
        $create('customer-vouchers-create');
        $create('customer-vouchers-update');
        $create('customer-vouchers-delete');
        $create('customer-segments-access');
        $create('customer-segments-create');
        $create('customer-segments-update');
        $create('customer-segments-delete');
        $create('crm-campaigns-access');
        $create('crm-campaigns-create');
        $create('crm-campaigns-update');
        $create('crm-campaigns-delete');
        $create('crm-reminders-access');

        // permisos de transacciones
        $create('transactions-access');
        $create('transactions-confirm-payment');

        // facturación CFDI México
        $create('quotations-access');
        $create('quotations-create');
        $create('quotations-update');
        $create('quotations-convert');
        $create('rentals-access');
        $create('rentals-create');
        $create('rentals-update');
        $create('cfdi-access');
        $create('cfdi-create');
        $create('cfdi-cancel');

        // acceso a la API del punto de venta móvil (capacidad Sanctum para /api/v1/pos/*)
        $create('pos-access');

        // permisos de cuentas por cobrar y por pagar
        $create('receivables-access');
        $create('receivables-pay');
        $create('receivables-approve-payments');
        $create('payables-access');
        $create('payables-pay');
        $create('suppliers-access');

        // permisos de reportes
        $create('reports-access');
        $create('profits-access');
        $create('commissions-access');
        $create('commissions-update');

        // configuración de pagos
        $create('payment-settings-access');
        $create('payment-settings-update');

        // inventarios físicos
        $create('stock-opnames-access');
        $create('stock-opnames-create');
        $create('stock-opnames-finalize');
        $create('stock-mutations-access');

        // devoluciones de venta
        $create('sales-returns-access');
        $create('sales-returns-create');
        $create('sales-returns-complete');

        // turnos de caja
        $create('cashier-shifts-access');
        $create('cashier-shifts-open');
        $create('cashier-shifts-close');
        $create('cashier-shifts-force-close');

        // registros de auditoría
        $create('audit-logs-access');

        // órdenes de compra
        $create('purchase-orders-access');
        $create('purchase-orders-create');
        $create('purchase-orders-update');
        $create('purchase-orders-delete');

        // recepciones de mercancía
        $create('goods-receivings-access');
        $create('goods-receivings-create');

        // devoluciones a proveedor
        $create('supplier-returns-access');
        $create('supplier-returns-create');
        $create('supplier-returns-update');

        // traspasos de existencia
        $create('stock-transfers-access');
        $create('stock-transfers-create');
        $create('stock-transfers-send');
        $create('stock-transfers-receive');
        $create('stock-transfers-cancel');

        // importar/exportar
        $create('products-import');
        $create('products-export');
        $create('customers-import');
        $create('customers-export');

        // aprobación de descuentos
        $create('discounts-approve');

        // listas de precios
        $create('price-lists-access');
        $create('price-lists-create');
        $create('price-lists-update');
        $create('price-lists-delete');

        // almacenes
        $create('warehouses-access');
        $create('warehouses-create');
        $create('warehouses-update');
        $create('warehouses-delete');

        // sucursales
        $create('outlets-access');
        $create('outlets-create');
        $create('outlets-update');
        $create('outlets-delete');

        // unidades
        $create('units-access');
        $create('units-create');
        $create('units-update');
        $create('units-delete');

        // WhatsApp
        $create('whatsapp-settings-access');
        $create('whatsapp-settings-update');

        // consumo en el local
        $create('dine-tables-access');
        $create('dine-tables-create');
        $create('dine-tables-update');
        $create('dine-tables-delete');
        $create('dine-orders-access');
        $create('dine-orders-process');
        $create('dine-bills-access');
        $create('dine-bills-process');

        // cocina
        $create('kitchen-access');
        $create('kitchen-process');
        $create('kitchen-manage');

        // modificadores
        $create('modifiers-access');
        $create('modifiers-create');
        $create('modifiers-edit');
        $create('modifiers-delete');

        // webhooks salientes
        $create('webhooks-access');
        $create('webhooks-create');
        $create('webhooks-update');
        $create('webhooks-delete');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
