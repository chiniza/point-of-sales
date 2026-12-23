<?php

namespace App\Actions\SalesReturn;

use App\Data\SalesReturn\CreateSalesReturnData;
use App\Data\SalesReturn\CreateSalesReturnItemData;
use App\Enums\SalesReturnStatus;
use App\Enums\SalesReturnType;
use App\Models\CustomerCredit;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Profit;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\CashierShiftService;
use App\Services\SalesReturnService;
use App\Services\StockMutationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompleteSalesReturnAction
{
    public function __construct(
        private readonly SalesReturnService $salesReturnService,
        private readonly CashierShiftService $cashierShiftService,
        private readonly StockMutationService $stockMutationService,
        private readonly AuditLogService $auditLogService,
    ) {}

    public function execute(SalesReturn $salesReturn, User $actor): SalesReturn
    {
        $result = DB::transaction(function () use ($salesReturn, $actor) {
            // Lock de la devolución dentro de la transacción: un doble clic o
            // dos cajeros completando a la vez se serializan aquí. Si ya está
            // completada es idempotente: se devuelve tal cual, sin reponer,
            // reembolsar ni auditar de nuevo (y sin exigir turno abierto).
            $locked = SalesReturn::query()->whereKey($salesReturn->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === SalesReturnStatus::Completed) {
                return ['salesReturn' => $locked, 'before' => null];
            }

            $this->salesReturnService->ensureDraft($locked);

            // Lock de la venta: dos borradores distintos de la misma venta no
            // pueden completarse a la vez y pasarse del vendido-devuelto.
            $transaction = Transaction::query()->whereKey($locked->transaction_id)->lockForUpdate()->firstOrFail();
            $transaction->load('details');
            // Receivable con lock antes de calcular el settlement.
            $transaction->setRelation('receivable', $transaction->receivable()->lockForUpdate()->first());
            $locked->setRelation('transaction', $transaction);
            $locked->load('items.product');

            if ($locked->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'sales_return' => 'Borrador de devolución aún no tiene artículo.',
                ]);
            }

            $before = $this->salesReturnService->auditPayload($locked);

            $activeShift = $this->cashierShiftService->requireActiveShiftForUser(
                $actor->id,
                lockForUpdate: true
            );

            // Recalculo servidor al completar: un borrador creado con la
            // lógica anterior (o manipulado) no reembolsa de más. Esto
            // acumula duplicados, prorratea descuentos, acota el precio de
            // cambio y revalida el tope vendido-devuelto ya con locks.
            $payload = $this->salesReturnService->prepareDraftPayload(
                $transaction,
                new CreateSalesReturnData(
                    returnType: $locked->return_type->value,
                    notes: $locked->notes,
                    items: $locked->items->map(fn (SalesReturnItem $item) => new CreateSalesReturnItemData(
                        transactionDetailId: (int) $item->transaction_detail_id,
                        qtyReturn: (int) $item->qty_return,
                        returnReason: $item->return_reason,
                        restockToInventory: (bool) $item->restock_to_inventory,
                        exchangeProductId: $item->exchange_product_id ? (int) $item->exchange_product_id : null,
                        exchangeQty: (int) ($item->exchange_qty ?? 0),
                        exchangeUnitPrice: $item->exchange_unit_price !== null ? (int) $item->exchange_unit_price : null,
                    ))->all(),
                ),
                excludeSalesReturnId: $locked->id,
            );

            $locked->items()->delete();
            $locked->items()->createMany($payload['items']);
            $locked->load('items.product');
            $locked->total_return_amount = $payload['total_return_amount'];

            $details = $transaction->details->keyBy('id');

            foreach ($locked->items as $item) {
                $detail = $details->get($item->transaction_detail_id);

                if ($item->restock_to_inventory && $item->product) {
                    $this->restockReturnedItem($locked, $item, $detail, $actor);
                }

                // Reversa de margen sobre el neto realmente reembolsado.
                $margin = (int) $item->subtotal - $this->returnedCost($item, $detail);

                Profit::create([
                    'transaction_id' => $locked->transaction_id,
                    'total' => -$margin,
                ]);
            }

            $this->applyExchangeEffects($locked, $actor);

            $settlement = $this->salesReturnService->calculateSettlement(
                $transaction,
                (int) $locked->total_return_amount,
                $locked->return_type->value
            );

            $locked->update([
                'cashier_shift_id' => $activeShift->id,
                'warehouse_id' => $transaction->warehouse_id,
                'return_type' => $settlement['return_type'],
                'refund_amount' => $settlement['refund_amount'],
                'credited_amount' => $settlement['credited_amount'],
                'total_return_amount' => $payload['total_return_amount'],
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            if ($transaction->payment_method === 'pay_later' && $transaction->receivable) {
                $receivable = $transaction->receivable;

                if ($receivable) {
                    $receivable->update([
                        'total' => $settlement['receivable_total_after'],
                        'status' => $this->salesReturnService->determineReceivableStatus(
                            total: $settlement['receivable_total_after'],
                            paid: (int) $receivable->paid,
                            dueDate: $receivable->due_date,
                        ),
                    ]);
                }
            }

            if (
                $locked->return_type === SalesReturnType::StoreCredit
                && $locked->customer_id
                && $locked->credited_amount > 0
            ) {
                CustomerCredit::create([
                    'customer_id' => $locked->customer_id,
                    'sales_return_id' => $locked->id,
                    'amount' => $locked->credited_amount,
                    'balance' => $locked->credited_amount,
                    'notes' => 'Saldo en tienda por devolución de venta '.$locked->code,
                ]);
            }

            return ['salesReturn' => $locked, 'before' => $before];
        });

        $salesReturn = $result['salesReturn'];
        $salesReturn->refresh();
        $salesReturn->load('items.product');

        if ($result['before'] !== null) {
            $this->auditLogService->log(
                event: 'sales_return.completed',
                module: 'sales_returns',
                auditable: $salesReturn,
                description: 'Devolución de venta se completó.',
                before: $result['before'],
                after: $this->salesReturnService->auditPayload($salesReturn),
            );
        }

        return $salesReturn;
    }

    private function returnedCost(SalesReturnItem $item, ?TransactionDetail $detail): int
    {
        $product = $item->product;

        if (! $product) {
            return 0;
        }

        if ($product->is_composite) {
            $product->loadMissing('components');

            return (int) round($product->components->sum(
                fn ($component) => $component->buy_price * (float) $component->pivot->qty
            ) * (int) $item->qty_return);
        }

        return (int) round(
            (int) $product->buy_price
            * (float) ($detail?->conversion_factor ?? 1)
            * (int) $item->qty_return
        );
    }

    private function restockReturnedItem(SalesReturn $salesReturn, SalesReturnItem $item, ?TransactionDetail $detail, User $actor): void
    {
        $product = Product::query()->whereKey($item->product_id)->lockForUpdate()->first();

        if (! $product) {
            return;
        }

        $warehouseId = $salesReturn->transaction->warehouse_id;

        // Compuesto: el checkout descuenta componentes, no el compuesto;
        // la devolución repone componentes en la misma proporción.
        if ($product->is_composite) {
            $product->load('components');

            foreach ($product->components as $component) {
                $componentQty = (int) round((float) $component->pivot->qty * (int) $item->qty_return);

                if ($componentQty > 0) {
                    $this->adjustStock($salesReturn, $component->id, $warehouseId, $componentQty, 'in', $item->return_reason, $actor);
                }
            }

            return;
        }

        if (! $product->tracksStock()) {
            return;
        }

        $baseQty = (int) round((int) $item->qty_return * (float) ($detail?->conversion_factor ?? 1));

        if ($baseQty < 1) {
            return;
        }

        $this->adjustStock($salesReturn, $product->id, $warehouseId, $baseQty, 'in', $item->return_reason, $actor);
        $this->restockBatches($salesReturn, $item, $detail, $baseQty);
    }

    /**
     * Repone lotes según las asignaciones de la venta, saltando lo ya
     * repuesto por devoluciones completadas anteriores de ese detalle.
     */
    private function restockBatches(SalesReturn $salesReturn, SalesReturnItem $item, ?TransactionDetail $detail, int $baseQty): void
    {
        if (! $detail) {
            return;
        }

        $allocations = $detail->batchAllocations()->orderBy('id')->get();

        if ($allocations->isEmpty()) {
            if ($detail->product_batch_id) {
                $b=ProductBatch::query()->whereKey($detail->product_batch_id)->lockForUpdate()->first(); if($b) $this->quarantineBatch($b, $baseQty, $salesReturn);
            }

            return;
        }

        $conversion = (float) ($detail->conversion_factor ?? 1);
        $alreadyRestockedQty = (int) SalesReturnItem::query()
            ->where('transaction_detail_id', $detail->id)
            ->where('restock_to_inventory', true)
            ->whereHas('salesReturn', fn ($query) => $query
                ->where('status', 'completed')
                ->where('id', '!=', $salesReturn->id))
            ->sum('qty_return');
        $skip = (int) round($alreadyRestockedQty * $conversion);
        $remaining = $baseQty;

        foreach ($allocations as $allocation) {
            if ($remaining < 1) {
                break;
            }

            $allocated = (int) $allocation->qty;

            if ($skip >= $allocated) {
                $skip -= $allocated;

                continue;
            }

            $take = min($allocated - $skip, $remaining);
            $skip = 0;
            $remaining -= $take;

            $b=ProductBatch::query()->whereKey($allocation->product_batch_id)->lockForUpdate()->first(); if($b) $this->quarantineBatch($b, $take, $salesReturn);
        }
    }

    private function quarantineBatch(ProductBatch $origin, int $qty, SalesReturn $salesReturn): void
    {
        // batch_number es único por producto/almacén: la cuarentena lleva
        // sufijo propio por devolución para no chocar con el lote original.
        ProductBatch::create([
            'product_id' => $origin->product_id,
            'warehouse_id' => $origin->warehouse_id,
            'batch_number' => $origin->batch_number.'-CUARENTENA-'.$salesReturn->id,
            'expired_at' => $origin->expired_at,
            'received_at' => now()->toDateString(),
            'stock' => $qty,
            'status' => 'quarantine',
            'unit_cost_cents' => $origin->unit_cost_cents ?? 0,
        ]);
    }

    /**
     * Cambio: el reemplazo sale de la misma sucursal. Stock de sucursal
     * (pivot) manda; sin fila pivot el disponible es 0, nunca se descuenta
     * del agregado global ni queda pivot negativo.
     */
    private function applyExchangeEffects(SalesReturn $salesReturn, User $actor): void
    {
        foreach ($salesReturn->items as $item) {
            if (! $item->exchange_product_id || $item->exchange_qty < 1) {
                continue;
            }

            $exchangeProduct = Product::query()
                ->whereKey($item->exchange_product_id)
                ->lockForUpdate()
                ->first();

            if (! $exchangeProduct || ! $exchangeProduct->is_active) {
                throw ValidationException::withMessages([
                    'sales_return' => 'Producto de reemplazo para el cambio no encontrado o inactivo.',
                ]);
            }

            $warehouseId = $salesReturn->transaction->warehouse_id;
            $exchangeQty = (int) $item->exchange_qty;
            $notes = 'Cambio de mercancía en la devolución '.$salesReturn->code;

            if ($exchangeProduct->is_composite) {
                $exchangeProduct->load('components');

                foreach ($exchangeProduct->components as $component) {
                    $componentQty = (int) round((float) $component->pivot->qty * $exchangeQty);

                    if ($componentQty > 0) {
                        $this->adjustStock($salesReturn, $component->id, $warehouseId, $componentQty, 'out', $notes, $actor);
                    }
                }
            } elseif ($exchangeProduct->tracksStock()) {
                $this->adjustStock($salesReturn, $exchangeProduct->id, $warehouseId, $exchangeQty, 'out', $notes, $actor);
                $this->decrementExchangeBatches($exchangeProduct, $warehouseId, $exchangeQty);
            }

            // Margen del reemplazo entregado.
            $exchangeCost = $exchangeProduct->is_composite
                ? (int) round($exchangeProduct->components->sum(
                    fn ($component) => $component->buy_price * (float) $component->pivot->qty
                ) * $exchangeQty)
                : (int) $exchangeProduct->buy_price * $exchangeQty;

            Profit::create([
                'transaction_id' => $salesReturn->transaction_id,
                'total' => ($exchangeQty * (int) ($item->exchange_unit_price ?? 0)) - $exchangeCost,
            ]);
        }
    }

    /**
     * Lotes del reemplazo: mismo criterio FEFO del checkout. Si hay lotes
     * en la sucursal y no cubren la cantidad, se bloquea (rollback total).
     */
    private function decrementExchangeBatches(Product $product, ?int $warehouseId, int $qty): void
    {
        if (! $warehouseId) {
            return;
        }

        $batches = ProductBatch::where('product_id', $product->id)
            ->where('warehouse_id', $warehouseId)
            ->where('stock', '>', 0)->sellable()
            ->where(function ($query) {
                $query->whereNull('expired_at')->orWhere('expired_at', '>', now());
            })
            ->fefo()
            ->lockForUpdate()
            ->get();

        if ($batches->isEmpty()) {
            return;
        }

        if ((int) $batches->sum('stock') < $qty) {
            throw ValidationException::withMessages([
                'sales_return' => 'La existencia por lote del producto de reemplazo ('.$product->title.') es insuficiente.',
            ]);
        }

        $remaining = $qty;

        foreach ($batches as $batch) {
            if ($remaining < 1) {
                break;
            }

            $take = min((int) $batch->stock, $remaining);
            $batch->decrement('stock', $take);
            $remaining -= $take;
        }
    }

    /**
     * Mueve stock de sucursal (pivot) y agregado global en la misma
     * transacción, con lock. Al reponer crea la fila pivot si falta (la
     * reposición ya no se pierde); al sacar exige pivot y agregado
     * suficientes para que ninguno quede negativo.
     */
    private function adjustStock(SalesReturn $salesReturn, int $productId, ?int $warehouseId, int $qty, string $direction, ?string $notes, User $actor): void
    {
        $product = Product::query()->whereKey($productId)->lockForUpdate()->firstOrFail();

        $pivotBefore = null;

        if ($warehouseId) {
            if ($direction === 'in') {
                DB::table('product_warehouse')->insertOrIgnore([
                    'product_id' => $product->id,
                    'warehouse_id' => $warehouseId,
                    'stock' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $pivot = DB::table('product_warehouse')
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->first();
            $pivotBefore = $pivot ? (int) $pivot->stock : 0;

            if ($direction === 'out' && $pivotBefore < $qty) {
                throw ValidationException::withMessages([
                    'sales_return' => 'La existencia en sucursal de '.$product->title.' es insuficiente. Disponible: '.$pivotBefore.'.',
                ]);
            }
        }

        $aggregateBefore = (int) $product->stock;

        if ($direction === 'out' && $aggregateBefore < $qty) {
            throw ValidationException::withMessages([
                'sales_return' => 'La existencia del producto de reemplazo ('.$product->title.') es insuficiente.',
            ]);
        }

        $delta = $direction === 'in' ? $qty : -$qty;
        $product->update(['stock' => $aggregateBefore + $delta]);

        if ($warehouseId) {
            DB::table('product_warehouse')
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouseId)
                ->update([
                    'stock' => $pivotBefore + $delta,
                    'updated_at' => now(),
                ]);
        }

        // La mutación refleja el stock de sucursal cuando hay sucursal
        // (mismo criterio que el checkout), si no el agregado.
        $stockBefore = $pivotBefore ?? $aggregateBefore;

        $this->stockMutationService->recordMutation(
            product: $product,
            warehouseId: $warehouseId,
            referenceType: 'sales_return',
            referenceId: $salesReturn->id,
            mutationType: $direction,
            qty: $qty,
            stockBefore: $stockBefore,
            stockAfter: $stockBefore + $delta,
            notes: $notes ?: 'Devolución de venta '.$salesReturn->code,
            userId: $actor->id,
        );
    }
}
