<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuditLegacyOutletCommand extends Command
{
    protected $signature = 'outlet:legacy-audit {--backfill : Completa solo los ID de almacén sin ambigüedad en movimientos de existencia}';

    protected $description = 'Clasifica los registros sin almacén sin cambiar los datos';

    public function handle(): int
    {
        $this->info($this->option('backfill')
            ? 'Auditoría de sucursales heredadas (modo de relleno; solo cambiarán los movimientos de existencia sin ambigüedad)'
            : 'Auditoría de sucursales heredadas (solo lectura; no se hizo relleno)');

        if ($this->option('backfill')) {
            $this->backfillStockMutations();
        }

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
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'warehouse_id')) {
                continue;
            }

            $count = DB::table($table)->whereNull('warehouse_id')->count();
            $this->line(sprintf('%-20s %d filas heredadas', $table, $count));
        }

        $this->line('Acción: asigna solo los registros confirmados y luego ejecuta outlet:audit --strict.');

        return self::SUCCESS;
    }

    private function backfillStockMutations(): void
    {
        $referenceTables = [
            'stock_opname' => 'stock_opnames',
            'sales_return' => 'sales_returns',
            'goods_receiving' => 'goods_receivings',
            'supplier_return' => 'supplier_returns',
        ];
        $updated = 0;
        $ambiguous = 0;

        DB::table('stock_mutations')
            ->whereNull('warehouse_id')
            ->orderBy('id')
            ->each(function ($mutation) use ($referenceTables, &$updated, &$ambiguous) {
                $table = $referenceTables[$mutation->reference_type] ?? null;
                if (! $table || ! Schema::hasTable($table) || ! Schema::hasColumn($table, 'warehouse_id')) {
                    $ambiguous++;

                    return;
                }

                $warehouseId = DB::table($table)
                    ->where('id', $mutation->reference_id)
                    ->value('warehouse_id');
                if (! $warehouseId) {
                    $ambiguous++;

                    return;
                }

                DB::table('stock_mutations')
                    ->where('id', $mutation->id)
                    ->update(['warehouse_id' => $warehouseId, 'updated_at' => now()]);
                $updated++;
            });

        $this->line("Movimientos de existencia completados: {$updated}");
        $this->line("Movimientos de existencia ambiguos restantes: {$ambiguous}");
    }
}
