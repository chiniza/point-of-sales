<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\Warehouse;
use App\Services\ReorderService;
use Illuminate\Console\Command;

class GenerateReorderCommand extends Command
{
    protected $signature = 'reorder:generate';

    protected $description = 'Crea borradores de órdenes de compra desde los puntos de reposición por existencia baja';

    public function handle(ReorderService $reorderService): int
    {
        // ponytail: first admin is the PO author; add per-warehouse assignment if needed
        $userId = User::role('super-admin')->orderBy('id')->value('id')
            ?? User::orderBy('id')->value('id');

        $warehouses = Warehouse::where('is_active', true)->orderBy('id')->get();

        if ($warehouses->isEmpty()) {
            $this->info('No hay almacenes activos.');

            return self::SUCCESS;
        }

        $created = 0;
        $hadLowStock = false;

        foreach ($warehouses as $warehouse) {
            $products = $reorderService->getLowStockProducts($warehouse->id);

            if ($products->isEmpty()) {
                continue;
            }

            $hadLowStock = true;

            $order = $reorderService->createDraftPurchaseOrder($products, $userId, $warehouse->id);

            if (! $order) {
                continue;
            }

            $created++;
            $this->info("Borrador de orden de compra #{$order->id} creado para {$warehouse->name} con {$order->items->count()} artículo(s).");
        }

        if ($created === 0) {
            $this->info($hadLowStock
                ? 'Se encontraron productos con existencia baja, pero sin cantidad de reposición para sugerir.'
                : 'No hay productos con existencia baja.');
        }

        return self::SUCCESS;
    }
}
