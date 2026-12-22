<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuditOutletCommand extends Command
{
    protected $signature = 'outlet:audit {--strict : Termina con error cuando las invariantes de despliegue no estén limpias}';

    protected $description = 'Reporta datos de sucursales, almacenes, asignaciones, ubicaciones heredadas y existencia sin cambiarlos';

    public function handle(): int
    {
        if (! Schema::hasTable('outlets') || ! Schema::hasTable('warehouses')) {
            $this->warn('El esquema de sucursales no está instalado. Ejecuta primero las migraciones.');

            return self::SUCCESS;
        }

        $this->info('Auditoría de datos de sucursales (solo lectura)');
        $this->line('Sucursales: '.DB::table('outlets')->count());
        $this->line('Sucursales activas: '.DB::table('outlets')->where('is_active', true)->count());
        $this->line('Sucursales con ventas activadas: '.DB::table('outlets')->where('is_sales_enabled', true)->count());
        $this->line('Almacenes: '.DB::table('warehouses')->count());
        $warehousesWithoutOutlet = DB::table('warehouses')->whereNull('outlet_id')->count();
        $this->line('Almacenes sin sucursal: '.$warehousesWithoutOutlet);
        $issues = $warehousesWithoutOutlet > 0
            ? ["{$warehousesWithoutOutlet} almacenes sin sucursal"]
            : [];
        if (Schema::hasTable('users') && Schema::hasTable('user_outlets')) {
            $usersWithoutAssignment = DB::table('users')
                ->whereNotExists(fn ($query) => $query->selectRaw('1')
                    ->from('user_outlets')
                    ->whereColumn('user_outlets.user_id', 'users.id'))
                ->count();
            $this->line('Usuarios sin sucursal asignada: '.$usersWithoutAssignment);
            if ($usersWithoutAssignment > 0) {
                $issues[] = "{$usersWithoutAssignment} usuarios sin sucursal asignada";
            }
        }
        if (Schema::hasTable('cashier_shifts')) {
            $this->line('Turnos abiertos: '.DB::table('cashier_shifts')->where('status', 'open')->count());
        }

        $issues = array_merge(
            $issues,
            $this->auditLegacyLocations(),
            $this->auditStock(),
            $this->auditSettings(),
            $this->auditPrincipal(),
        );

        if ($this->option('strict') && $issues !== []) {
            $this->error('La auditoría estricta falló: '.implode('; ', $issues));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function auditLegacyLocations(): array
    {
        $issues = [];
        foreach ([
            'transactions',
            'carts',
            'stock_mutations',
            'cashier_shifts',
            'purchase_orders',
            'goods_receivings',
            'supplier_returns',
            'stock_opnames',
        ] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'warehouse_id')) {
                $count = DB::table($table)->whereNull('warehouse_id')->count();
                $this->line("{$table} sin almacén: {$count}");
                if ($count > 0) {
                    $issues[] = "{$table} tiene {$count} filas heredadas";
                }
            }
        }

        return $issues;
    }

    private function auditStock(): array
    {
        if (! Schema::hasTable('products') || ! Schema::hasTable('product_warehouse')) {
            return [];
        }

        $mismatches = DB::table('products')
            ->leftJoin('product_warehouse', 'product_warehouse.product_id', '=', 'products.id')
            ->select('products.id')
            ->selectRaw('products.stock, COALESCE(SUM(product_warehouse.stock), 0) AS pivot_total')
            ->groupBy('products.id', 'products.stock')
            ->havingRaw('products.stock <> pivot_total')
            ->count();

        $this->line("Diferencias de existencia de productos: {$mismatches}");

        return $mismatches > 0 ? ["{$mismatches} diferencias de existencia de productos"] : [];
    }

    private function auditSettings(): array
    {
        $issues = [];
        foreach (['settings', 'payment_settings', 'bank_accounts'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'outlet_id')) {
                continue;
            }

            $global = DB::table($table)->whereNull('outlet_id')->count();
            $scoped = DB::table($table)->whereNotNull('outlet_id')->count();
            $this->line("{$table}: {$global} globales, {$scoped} por sucursal");
        }

        return $issues;
    }

    private function auditPrincipal(): array
    {
        $principal = DB::table('outlets')->where('code', 'PRINCIPAL')->first();
        if (! $principal) {
            // Single-outlet installs (setup single mode) have no PRINCIPAL.
            if (DB::table('outlets')->count() > 1) {
                $this->warn('Sucursal PRINCIPAL no encontrada.');

                return ['Sucursal PRINCIPAL no encontrada'];
            }

            $this->line('Sucursal PRINCIPAL no encontrada (instalación de una sola sucursal).');

            return [];
        }

        $this->line('Ventas activadas en PRINCIPAL: '.((int) $principal->is_sales_enabled ? 'sí' : 'no'));
        $this->line('Almacenes de PRINCIPAL: '.DB::table('warehouses')->where('outlet_id', $principal->id)->count());

        // En instalación de una sola sucursal, PRINCIPAL es la tienda y vende.
        $singleOutlet = DB::table('outlets')->count() === 1;

        return $principal->is_sales_enabled && ! $singleOutlet ? ['PRINCIPAL tiene las ventas activadas'] : [];
    }
}
