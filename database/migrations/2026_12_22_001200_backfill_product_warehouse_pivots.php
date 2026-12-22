<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill de pivots product_warehouse faltantes (P0-4 residual).
 *
 * Desde P0-4, sucursal sin fila pivot = stock 0 en esa sucursal (ya no
 * cae al agregado global). Productos creados antes/importados con pivot
 * en un solo almacén quedaban sin fila en las demás sucursales activas:
 * esta migración les crea la fila en 0 para que el stock por sucursal
 * sea explícito y editable/traspasable, sin inventar existencias.
 *
 * Única excepción segura: si hay exactamente UN almacén activo y el
 * producto no tiene pivot en ningún almacén, el agregado products.stock
 * solo puede ser de ese almacén (por eliminación), así que el pivot
 * nace con el agregado y el producto sigue vendible como antes.
 *
 * Con 2+ almacenes activos y producto sin ningún pivot, el agregado
 * NO se asigna a la principal ni a ninguna sucursal: inventaría la
 * ubicación. Nacen filas en 0 y el agregado queda descuadrado contra
 * la suma de pivots a propósito, visible en `inventory:reconcile`
 * (sin --fix) para asignarlo a mano (conteo/traspaso) donde realmente
 * esté. No correr reconcile --fix sobre esos productos antes de
 * asignarlos: pondría products.stock en la suma pivot (0).
 *
 * Idempotente: insertOrIgnore sobre el unique (product_id,
 * warehouse_id); re-ejecutarla no duplica ni pisa stock existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products')
            || ! Schema::hasTable('warehouses')
            || ! Schema::hasTable('product_warehouse')) {
            return;
        }

        $activeWarehouseIds = DB::table('warehouses')
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($activeWarehouseIds === []) {
            return;
        }

        $singleActiveWarehouseId = count($activeWarehouseIds) === 1
            ? $activeWarehouseIds[0]
            : null;
        $now = now();

        DB::table('products')
            ->select('id', 'stock')
            ->orderBy('id')
            ->chunkById(500, function ($products) use ($activeWarehouseIds, $singleActiveWarehouseId, $now) {
                $productIds = $products->pluck('id')->map(fn ($id) => (int) $id)->all();

                $existing = DB::table('product_warehouse')
                    ->whereIn('product_id', $productIds)
                    ->get(['product_id', 'warehouse_id'])
                    ->groupBy('product_id');

                $rows = [];
                foreach ($products as $product) {
                    $productId = (int) $product->id;
                    $pivotWarehouseIds = ($existing->get($productId) ?? collect())
                        ->pluck('warehouse_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();

                    foreach ($activeWarehouseIds as $warehouseId) {
                        if (in_array($warehouseId, $pivotWarehouseIds, true)) {
                            continue;
                        }

                        $stock = $singleActiveWarehouseId === $warehouseId
                            && $pivotWarehouseIds === []
                                ? max(0, (int) $product->stock)
                                : 0;

                        $rows[] = [
                            'product_id' => $productId,
                            'warehouse_id' => $warehouseId,
                            'stock' => $stock,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }

                if ($rows !== []) {
                    DB::table('product_warehouse')->insertOrIgnore($rows);
                }
            });
    }

    public function down(): void
    {
        // Sin reversa: no se puede distinguir una fila creada por el
        // backfill de una preexistente, y borrar filas podría eliminar
        // stock real capturado después en esa sucursal.
    }
};
