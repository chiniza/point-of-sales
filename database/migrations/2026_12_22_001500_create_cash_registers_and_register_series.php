<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cajas múltiples por sucursal.
 *
 * cash_registers: cada sucursal (warehouse operativo + su outlet) puede
 * tener varias cajas, cada una con papel 58/80, impresora propia y serie
 * de ticket de venta propia (document_series.cash_register_id; null =
 * serie de la sucursal, que siguen usando los demás documentos).
 *
 * cashier_shifts.cash_register_id / transactions.cash_register_id:
 * nullable para compatibilidad (turnos/ventas previos y sucursales sin
 * cajas configuradas).
 *
 * La unicidad de la serie pasa de (warehouse, tipo) a
 * (warehouse, tipo, caja): como un único con NULL no colisiona en
 * MySQL/SQLite, se agrega la columna generada cash_register_key
 * (COALESCE(cash_register_id, 0)) y el único va sobre ella, para que
 * insertOrIgnore siga siendo atómico también en la serie de sucursal.
 *
 * Backfill idempotente: "Caja 1" (código C1) por cada warehouse activo
 * de venta existente, con el papel heredado del setting de su sucursal.
 * En una base limpia (tests) todavía no hay warehouses y no crea nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cash_registers')) {
            Schema::create('cash_registers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('outlet_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
                $table->string('name', 100);
                $table->string('code', 30);
                // 58 | 80 (mm de papel térmico de esta caja).
                $table->unsignedTinyInteger('paper_size')->default(80);
                $table->string('printer_name', 150)->nullable();
                // usb (WebUSB) | network (TCP/IP), como el setting de sucursal.
                $table->string('printer_mode', 20)->nullable();
                $table->string('printer_host', 255)->nullable();
                $table->unsignedInteger('printer_port')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
                // Código único por sucursal (warehouse = sucursal operativa).
                $table->unique(['warehouse_id', 'code']);
                $table->index(['warehouse_id', 'is_active']);
            });
        }

        foreach (['cashier_shifts', 'transactions'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'cash_register_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->foreignId('cash_register_id')->nullable()->constrained('cash_registers')->nullOnDelete();
                    $table->index('cash_register_id');
                });
            }
        }

        if (Schema::hasTable('document_series') && ! Schema::hasColumn('document_series', 'cash_register_id')) {
            Schema::table('document_series', function (Blueprint $table) {
                $table->foreignId('cash_register_id')->nullable()->constrained('cash_registers')->cascadeOnDelete();
            });
            Schema::table('document_series', function (Blueprint $table) {
                $table->unsignedBigInteger('cash_register_key')
                    ->storedAs('COALESCE(cash_register_id, 0)');
            });
            Schema::table('document_series', function (Blueprint $table) {
                $table->dropUnique(['warehouse_id', 'document_type']);
                $table->unique(
                    ['warehouse_id', 'document_type', 'cash_register_key'],
                    'document_series_warehouse_type_register_unique'
                );
            });
        }

        if (Schema::hasTable('document_folio_allocations')
            && ! Schema::hasColumn('document_folio_allocations', 'cash_register_id')) {
            Schema::table('document_folio_allocations', function (Blueprint $table) {
                $table->foreignId('cash_register_id')->nullable()->constrained('cash_registers')->nullOnDelete();
            });
        }

        $this->backfillFirstRegisterPerSalesWarehouse();
    }

    private function backfillFirstRegisterPerSalesWarehouse(): void
    {
        if (! Schema::hasTable('warehouses')) {
            return;
        }

        // Caja por sucursal, no por almacén: solo el almacén de venta
        // (main/branch) de cada outlet; un almacén tipo warehouse
        // (p. ej. Rentas) nunca lleva caja.
        $warehouses = DB::table('warehouses')
            ->where('is_active', true)
            ->whereIn('type', ['main', 'branch'])
            ->orderBy('sort_order')->orderBy('code')
            ->get(['id', 'outlet_id'])
            ->unique(fn ($warehouse) => $warehouse->outlet_id ?? 'wh-'.$warehouse->id);

        foreach ($warehouses as $warehouse) {
            $outletId = $warehouse->outlet_id !== null ? (int) $warehouse->outlet_id : null;

            if ($outletId !== null && Schema::hasTable('outlets')) {
                $outlet = DB::table('outlets')->where('id', $outletId)->first(['is_active', 'is_sales_enabled']);
                // Solo sucursales de venta: un almacén central no vende
                // por caja. Sin outlet (legado) sí se crea.
                if (! $outlet || ! $outlet->is_active || ! $outlet->is_sales_enabled) {
                    continue;
                }
            }

            $paperSize = 80;
            if (Schema::hasTable('settings') && Schema::hasColumn('settings', 'outlet_id')) {
                $legacy = DB::table('settings')
                    ->where('key', 'printer_paper_size')
                    ->where(function ($query) use ($outletId) {
                        $query->where('outlet_id', $outletId);
                        if ($outletId !== null) {
                            $query->orWhereNull('outlet_id');
                        }
                    })
                    ->orderByRaw('CASE WHEN outlet_id IS NULL THEN 1 ELSE 0 END')
                    ->value('value');
                $paperSize = $legacy === '58mm' ? 58 : 80;
            }

            // insertOrIgnore sobre el único (warehouse, code): re-correr
            // la migración o un backfill previo no duplica la Caja 1.
            DB::table('cash_registers')->insertOrIgnore([
                'outlet_id' => $outletId,
                'warehouse_id' => (int) $warehouse->id,
                'name' => 'Caja 1',
                'code' => 'C1',
                'paper_size' => $paperSize,
                'is_active' => true,
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('document_folio_allocations')
            && Schema::hasColumn('document_folio_allocations', 'cash_register_id')) {
            Schema::table('document_folio_allocations', function (Blueprint $table) {
                $table->dropConstrainedForeignId('cash_register_id');
            });
        }

        if (Schema::hasTable('document_series') && Schema::hasColumn('document_series', 'cash_register_id')) {
            // Al revertir se pierden las series por caja (quedan las de
            // sucursal); sin esto el único viejo no se puede restaurar.
            DB::table('document_series')->whereNotNull('cash_register_id')->delete();
            Schema::table('document_series', function (Blueprint $table) {
                $table->dropUnique('document_series_warehouse_type_register_unique');
                $table->dropColumn('cash_register_key');
            });
            Schema::table('document_series', function (Blueprint $table) {
                $table->dropConstrainedForeignId('cash_register_id');
                $table->unique(['warehouse_id', 'document_type']);
            });
        }

        foreach (['cashier_shifts', 'transactions'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'cash_register_id')) {
                // SQLite no suelta la columna con su índice encima.
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropIndex(['cash_register_id']);
                });
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropConstrainedForeignId('cash_register_id');
                });
            }
        }

        Schema::dropIfExists('cash_registers');
    }
};
