<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Corrección: las cajas son por sucursal, no por almacén. El backfill
 * de 001500 creó una "Caja 1" por cada almacén activo de una sucursal
 * con ventas (p. ej. el almacén Rentas). Se eliminan las cajas en
 * almacenes no-venta (type=warehouse o outlet sin ventas/inactivo) y
 * las "Caja 1" duplicadas de una misma sucursal fuera de su almacén
 * de venta. Sin historial se borran (su serie cae en cascada); con
 * turnos/ventas solo se desactivan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cash_registers') || ! Schema::hasTable('warehouses')) {
            return;
        }

        $warehouses = DB::table('warehouses')->get(['id', 'outlet_id', 'type', 'is_active', 'sort_order', 'code'])
            ->keyBy('id');
        $outlets = Schema::hasTable('outlets')
            ? DB::table('outlets')->get(['id', 'is_active', 'is_sales_enabled'])->keyBy('id')
            : collect();

        $isSalesWarehouse = function ($warehouse) use ($outlets): bool {
            if (! $warehouse || ! $warehouse->is_active || $warehouse->type === 'warehouse') {
                return false;
            }
            if ($warehouse->outlet_id === null) {
                return true;
            }
            $outlet = $outlets->get($warehouse->outlet_id);

            return $outlet && $outlet->is_active && $outlet->is_sales_enabled;
        };

        // Almacén de venta preferido por sucursal (main antes que branch).
        $preferred = [];
        foreach ($warehouses->sortBy([['sort_order', 'asc'], ['code', 'asc']]) as $warehouse) {
            if ($warehouse->outlet_id !== null && $isSalesWarehouse($warehouse)
                && ! isset($preferred[$warehouse->outlet_id])) {
                $preferred[$warehouse->outlet_id] = (int) $warehouse->id;
            }
        }

        foreach (DB::table('cash_registers')->get() as $register) {
            $warehouse = $warehouses->get($register->warehouse_id);
            $invalid = ! $isSalesWarehouse($warehouse)
                || ($register->outlet_id !== null
                    && isset($preferred[$register->outlet_id])
                    && (int) $register->warehouse_id !== $preferred[$register->outlet_id]
                    && $register->code === 'C1' && $register->name === 'Caja 1');
            if (! $invalid) {
                continue;
            }

            $hasHistory = (Schema::hasTable('cashier_shifts')
                    && DB::table('cashier_shifts')->where('cash_register_id', $register->id)->exists())
                || (Schema::hasTable('transactions')
                    && DB::table('transactions')->where('cash_register_id', $register->id)->exists());

            if ($hasHistory) {
                DB::table('cash_registers')->where('id', $register->id)
                    ->update(['is_active' => false, 'updated_at' => now()]);
            } else {
                DB::table('cash_registers')->where('id', $register->id)->delete();
            }
        }
    }

    public function down(): void
    {
        // Sin reversa: las cajas borradas eran duplicadas/no-venta.
    }
};
