<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class InventoryReconcileCommand extends Command
{
    protected $signature = 'inventory:reconcile {--fix : Ajusta products.stock a la suma de la existencia por almacén}';

    protected $description = 'Compara products.stock heredado contra el total pivote por almacén y reporta (o corrige) las diferencias';

    public function handle(): int
    {
        $rows = Product::query()
            ->select('products.id', 'products.title', 'products.stock')
            ->selectRaw('COALESCE(SUM(product_warehouse.stock), 0) AS pivot_total')
            ->leftJoin('product_warehouse', 'product_warehouse.product_id', '=', 'products.id')
            ->groupBy('products.id', 'products.title', 'products.stock')
            ->get();

        $mismatches = $rows->filter(fn ($row) => (int) $row->stock !== (int) $row->pivot_total);

        if ($mismatches->isEmpty()) {
            $this->info('El inventario es consistente (products.stock coincide con los totales por almacén).');

            return self::SUCCESS;
        }

        $this->warn("Se encontraron {$mismatches->count()} producto(s) donde products.stock difiere del total por almacén.");

        foreach ($mismatches as $row) {
            $this->line(sprintf(
                '  #%d %s — products.stock: %d, total pivote: %d',
                $row->id,
                $row->title,
                (int) $row->stock,
                (int) $row->pivot_total
            ));
        }

        if (! $this->option('fix')) {
            $this->info('Ejecuta con --fix para alinear products.stock a los totales pivote.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($mismatches) {
            foreach ($mismatches as $row) {
                Product::whereKey($row->id)->update(['stock' => (int) $row->pivot_total]);
            }
        });

        $this->info('Corregido: products.stock alineado a los totales por almacén.');

        return self::SUCCESS;
    }
}
