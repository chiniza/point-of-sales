<?php

namespace Database\Seeders;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * DORMIDO (TMHC/MX): datos de demostración del restaurante indonesio
 * original (Cafeatrya). No forma parte de DatabaseSeeder y NO debe
 * correrse en producción ni en la tienda real; solo lo invoca
 * DemoSeeder de forma explícita y optativa. Los textos de ejemplo
 * que queden en indonesio/inglés son datos demo dormidos, no textos
 * de la interfaz.
 */
class DemoDatabaseResetter
{
    public function reset(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('El restablecimiento de datos demo está desactivado en producción.');
        }

        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $supportedDrivers = ['sqlite', 'mysql', 'mariadb'];

        if (! in_array($connection->getDriverName(), $supportedDrivers, true)) {
            throw new RuntimeException('El restablecimiento de datos demo no es compatible con este controlador de base de datos.');
        }

        $migrationTable = $connection->getTablePrefix().config('database.migrations.table', 'migrations');
        $protectedTables = array_filter([
            $migrationTable,
            ...array_map(
                fn (string $table) => $connection->getTablePrefix().$table,
                [
                    'settings',
                    'payment_settings',
                    'indonesia_provinces',
                    'indonesia_cities',
                    'indonesia_districts',
                    'indonesia_villages',
                ],
            ),
        ]);
        $database = $connection->getDatabaseName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $applicationSchema = DB::selectOne('SELECT DATABASE() as database_name')->database_name;

            if ($database !== $applicationSchema) {
                throw new RuntimeException('Se rechaza el restablecimiento porque la base de datos configurada no coincide con el esquema activo.');
            }
        }

        if (preg_match('/(^|[_-])(production|prod|live)([_-]|$)/i', $database) === 1) {
            throw new RuntimeException('El restablecimiento de datos demo está desactivado para bases de datos de producción.');
        }

        $schema = Schema::connection($connection->getName());
        $tables = collect($schema->getTables())
            ->filter(fn (array $table) => ! in_array($driver, ['mysql', 'mariadb'], true) || $table['schema'] === $database)
            ->pluck('name')
            ->reject(fn (string $table) => in_array($table, $protectedTables, true))
            ->values()
            ->all();

        $deleteOrder = $this->deleteOrder($tables, $schema);

        $reset = function () use ($deleteOrder, $driver): void {
            $delete = function () use ($deleteOrder): void {
                foreach ($deleteOrder as $table) {
                    DB::table($table)->delete();
                }
            };

            if ($driver === 'sqlite') {
                $delete();

                return;
            }

            Schema::withoutForeignKeyConstraints($delete);
        };

        if ($driver === 'sqlite') {
            $reset();

            return;
        }

        DB::transaction($reset);
    }

    private function deleteOrder(array $tables, $schema): array
    {
        $tableSet = array_fill_keys($tables, true);
        $dependencies = [];

        foreach ($tables as $table) {
            foreach ($schema->getForeignKeys($table) as $foreignKey) {
                $parent = $foreignKey['foreign_table'];

                if (isset($tableSet[$parent]) && $parent !== $table) {
                    $dependencies[$parent][] = $table;
                }
            }
        }

        $ordered = [];
        $visiting = [];
        $visited = [];
        $visit = function (string $table) use (&$visit, &$ordered, &$visiting, &$visited, $dependencies): void {
            if (isset($visited[$table])) {
                return;
            }

            if (isset($visiting[$table])) {
                throw new RuntimeException('El restablecimiento demo no puede ordenar dependencias cíclicas de claves foráneas.');
            }

            $visiting[$table] = true;

            foreach ($dependencies[$table] ?? [] as $child) {
                $visit($child);
            }

            unset($visiting[$table]);
            $visited[$table] = true;
            $ordered[] = $table;
        };

        foreach ($tables as $table) {
            $visit($table);
        }

        return $ordered;
    }

    public function assertInventoryAggregate(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasTable('product_warehouse')) {
            throw new RuntimeException('La siembra demo requiere las tablas de productos y de existencia por almacén.');
        }

        $inconsistent = DB::table('products')
            ->leftJoin('product_warehouse', 'products.id', '=', 'product_warehouse.product_id')
            ->select('products.id', 'products.stock')
            ->selectRaw('COALESCE(SUM(product_warehouse.stock), 0) as warehouse_stock')
            ->groupBy('products.id', 'products.stock')
            ->havingRaw('products.stock != COALESCE(SUM(product_warehouse.stock), 0)')
            ->exists();

        if ($inconsistent) {
            throw new RuntimeException('La siembra demo produjo totales de existencia inconsistentes entre productos y almacenes.');
        }
    }
}
