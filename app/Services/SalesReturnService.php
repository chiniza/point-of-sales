<?php

namespace App\Services;

use App\Data\SalesReturn\CreateSalesReturnData;
use App\Data\SalesReturn\CreateSalesReturnItemData;
use App\Enums\PaymentStatus;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesReturnService
{
    public function prepareDraftPayload(Transaction $transaction, CreateSalesReturnData $data, ?int $excludeSalesReturnId = null): array
    {
        $details = $transaction->details->keyBy('id');
        $returnedQtyMap = $this->getCompletedReturnedQtyMap($transaction->id, $excludeSalesReturnId);
        $returnedAmountMap = $this->getCompletedReturnedAmountMap($transaction->id, $excludeSalesReturnId);
        $lineNetMap = $this->lineNetAmounts($transaction);

        $returnType = $data->returnType;

        if (! $transaction->customer_id) {
            $returnType = 'refund_cash';
        }

        // Renglones duplicados del mismo detalle se acumulan ANTES de validar
        // el tope vendido-devuelto; si no, 2+2 pasaba contra un vendido de 3.
        $merged = $this->mergeDuplicateItems($data->items);

        $items = collect($merged)
            ->map(function (CreateSalesReturnItemData $item) use ($details, $returnedQtyMap, $returnedAmountMap, $lineNetMap) {
                $detail = $details->get($item->transactionDetailId);

                if (! $detail) {
                    throw ValidationException::withMessages([
                        'items' => 'Hay artículos a devolver que no coinciden con la transacción de origen.',
                    ]);
                }

                $qtyReturn = $item->qtyReturn;
                $qtySold = (int) $detail->qty;

                if ($qtySold < 1) {
                    throw ValidationException::withMessages([
                        'items' => 'Hay artículos a devolver con cantidad vendida inválida.',
                    ]);
                }

                $qtyReturnedBefore = (int) ($returnedQtyMap[$detail->id] ?? 0);
                $remainingQty = $qtySold - $qtyReturnedBefore;

                if ($qtyReturn > $remainingQty) {
                    throw ValidationException::withMessages([
                        'items' => 'La cantidad a devolver supera la cantidad restante que se puede devolver.',
                    ]);
                }

                if (blank($item->returnReason)) {
                    throw ValidationException::withMessages([
                        'items' => 'El motivo de la devolución debe completarse para cada artículo a devolver.',
                    ]);
                }

                $exchange = null;

                if ($item->exchangeProductId && $item->exchangeQty > 0) {
                    $exchangeProduct = Product::find($item->exchangeProductId);

                    if (! $exchangeProduct || ! $exchangeProduct->is_active) {
                        throw ValidationException::withMessages([
                            'items' => 'Producto de reemplazo para el cambio no encontrado o inactivo.',
                        ]);
                    }

                    if ($item->exchangeQty > $qtyReturn) {
                        throw ValidationException::withMessages([
                            'items' => 'La cantidad de cambio no puede superar la cantidad a devolver de ese artículo.',
                        ]);
                    }

                    // Tope servidor: el cliente nunca fija un precio de cambio
                    // mayor al precio de venta vigente del reemplazo.
                    $serverPrice = max(0, (int) $exchangeProduct->sell_price);
                    $exchangeUnitPrice = $item->exchangeUnitPrice === null
                        ? $serverPrice
                        : max(0, min($item->exchangeUnitPrice, $serverPrice));

                    $exchange = [
                        'exchange_product_id' => $exchangeProduct->id,
                        'exchange_qty' => $item->exchangeQty,
                        'exchange_unit_price' => $exchangeUnitPrice,
                    ];
                }

                // detail.price es el TOTAL de la línea (CheckoutService guarda
                // line_total), ya con promo. Se prorratea por cantidad sobre el
                // neto de línea (descuentos de orden repartidos) y de forma
                // acumulada: devolver en partes suma exactamente el neto, sin
                // pasarse por redondeo ni por devoluciones previas.
                $lineNet = (int) ($lineNetMap[$detail->id] ?? 0);
                $alreadyRefunded = (int) ($returnedAmountMap[$detail->id] ?? 0);
                $cumulativeTarget = (int) round($lineNet * ($qtyReturnedBefore + $qtyReturn) / $qtySold);
                $subtotal = max(0, min($cumulativeTarget - $alreadyRefunded, $lineNet - $alreadyRefunded));

                return array_merge([
                    'transaction_detail_id' => $detail->id,
                    'product_id' => $detail->product_id,
                    'qty_sold' => $qtySold,
                    'qty_returned_before' => $qtyReturnedBefore,
                    'qty_return' => $qtyReturn,
                    'unit_price' => (int) round($lineNet / $qtySold),
                    'subtotal' => $subtotal,
                    'return_reason' => trim($item->returnReason),
                    'restock_to_inventory' => $item->restockToInventory,
                ], $exchange ?? []);
            })
            ->values();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'Elige al menos un artículo a devolver con cantidad mayor a 0.',
            ]);
        }

        // Neto a favor del cliente: valor devuelto menos valor del reemplazo.
        // Puede ser negativo si el reemplazo es más caro (el cliente debe la
        // diferencia); el reembolso/saldo se acota a >= 0 en el settlement.
        $totalReturnAmount = (int) $items->sum('subtotal')
            - (int) $items->sum(
                fn (array $item) => ($item['exchange_qty'] ?? 0) * ($item['exchange_unit_price'] ?? 0)
            );

        $settlement = $this->calculateSettlement($transaction, $totalReturnAmount, $returnType);

        return [
            'return_type' => $settlement['return_type'],
            'notes' => $data->notes,
            'refund_amount' => $settlement['refund_amount'],
            'credited_amount' => $settlement['credited_amount'],
            'total_return_amount' => $totalReturnAmount,
            'items' => $items->all(),
        ];
    }

    /**
     * Acumula renglones repetidos del mismo detalle en uno solo.
     *
     * @param  CreateSalesReturnItemData[]  $items
     * @return CreateSalesReturnItemData[]
     */
    private function mergeDuplicateItems(array $items): array
    {
        $byDetail = [];

        foreach ($items as $item) {
            if ($item->qtyReturn < 1) {
                continue;
            }

            $existing = $byDetail[$item->transactionDetailId] ?? null;

            if (! $existing) {
                $byDetail[$item->transactionDetailId] = $item;

                continue;
            }

            $exchangeProductId = $existing->exchangeProductId ?: $item->exchangeProductId;

            if ($existing->exchangeProductId && $item->exchangeProductId
                && $existing->exchangeProductId !== $item->exchangeProductId) {
                throw ValidationException::withMessages([
                    'items' => 'Un mismo artículo a devolver no puede tener dos productos de reemplazo distintos.',
                ]);
            }

            $exchangePrices = array_filter(
                [$existing->exchangeUnitPrice, $item->exchangeUnitPrice],
                fn ($price) => $price !== null
            );

            $byDetail[$item->transactionDetailId] = new CreateSalesReturnItemData(
                transactionDetailId: $item->transactionDetailId,
                qtyReturn: $existing->qtyReturn + $item->qtyReturn,
                returnReason: filled($existing->returnReason) ? $existing->returnReason : $item->returnReason,
                // Solo se repone si todos los renglones lo piden.
                restockToInventory: $existing->restockToInventory && $item->restockToInventory,
                exchangeProductId: $exchangeProductId,
                exchangeQty: $existing->exchangeQty + $item->exchangeQty,
                exchangeUnitPrice: $exchangePrices === [] ? null : min($exchangePrices),
            );
        }

        return array_values($byDetail);
    }

    /**
     * Neto pagado por línea: total de línea menos su parte proporcional de
     * los descuentos de orden (manual + lealtad + cupón), repartidos por
     * peso de línea con redondeo acumulado para que sumen exacto.
     * El envío no se reembolsa. La promo ya viene restada en detail.price.
     *
     * @return array<int, int> detail_id => neto
     */
    private function lineNetAmounts(Transaction $transaction): array
    {
        $details = $transaction->details->sortBy('id')->values();
        $linesTotal = (int) $details->sum(fn ($detail) => max(0, (int) $detail->price));

        $orderDiscount = max(0, (int) ($transaction->discount ?? 0))
            + max(0, (int) ($transaction->loyalty_discount_total ?? 0))
            + max(0, (int) ($transaction->customer_voucher_discount ?? 0));
        $orderDiscount = min($orderDiscount, $linesTotal);

        $nets = [];
        $cumulativeLine = 0;
        $cumulativeAllocated = 0;

        foreach ($details as $detail) {
            $line = max(0, (int) $detail->price);
            $cumulativeLine += $line;
            $allocatedTarget = $linesTotal > 0
                ? (int) round($orderDiscount * $cumulativeLine / $linesTotal)
                : 0;
            $allocated = $allocatedTarget - $cumulativeAllocated;
            $cumulativeAllocated = $allocatedTarget;

            $nets[$detail->id] = max(0, $line - $allocated);
        }

        return $nets;
    }

    public function calculateSettlement(Transaction $transaction, int $totalReturnAmount, string $returnType): array
    {
        $resolvedReturnType = ! $transaction->customer_id && $returnType === 'store_credit'
            ? 'refund_cash'
            : $returnType;

        $refundAmount = 0;
        $creditedAmount = 0;
        $receivableTotalAfter = null;

        if ($transaction->payment_method === 'pay_later' && $transaction->receivable) {
            $currentTotal = (int) $transaction->receivable->total;
            $paid = (int) $transaction->receivable->paid;
            // Sin tope inferior en 0 cuando el total es negativo (cambio más
            // caro): la deuda crece por la diferencia.
            $receivableTotalAfter = max(0, $currentTotal - $totalReturnAmount);
            $settlementAmount = max(0, $paid - $receivableTotalAfter);

            if ($resolvedReturnType === 'store_credit') {
                $creditedAmount = $settlementAmount;
            } else {
                $refundAmount = $settlementAmount;
            }
        } elseif ($transaction->payment_status === PaymentStatus::Paid) {
            $settlementAmount = max(0, $totalReturnAmount);

            if ($resolvedReturnType === 'store_credit') {
                $creditedAmount = $settlementAmount;
            } else {
                $refundAmount = $settlementAmount;
            }
        }

        return [
            'return_type' => $resolvedReturnType,
            'refund_amount' => $refundAmount,
            'credited_amount' => $creditedAmount,
            'receivable_total_after' => $receivableTotalAfter,
        ];
    }

    public function determineReceivableStatus(int $total, int $paid, $dueDate): string
    {
        if ($paid >= $total) {
            return 'paid';
        }

        if ($paid > 0) {
            return 'partial';
        }

        if ($dueDate && now()->startOfDay()->gt($dueDate->copy()->startOfDay())) {
            return 'overdue';
        }

        return 'unpaid';
    }

    public function getCompletedReturnedQtyMap(int $transactionId, ?int $excludeSalesReturnId = null): Collection
    {
        return SalesReturnItem::query()
            ->selectRaw('transaction_detail_id, COALESCE(SUM(qty_return), 0) as total_qty')
            ->whereHas('salesReturn', function (Builder $query) use ($transactionId, $excludeSalesReturnId) {
                $query->where('transaction_id', $transactionId)
                    ->where('status', 'completed');

                if ($excludeSalesReturnId) {
                    $query->where('id', '!=', $excludeSalesReturnId);
                }
            })
            ->groupBy('transaction_detail_id')
            ->pluck('total_qty', 'transaction_detail_id');
    }

    public function getCompletedReturnedAmountMap(int $transactionId, ?int $excludeSalesReturnId = null): Collection
    {
        return SalesReturnItem::query()
            ->selectRaw('transaction_detail_id, COALESCE(SUM(subtotal), 0) as total_amount')
            ->whereHas('salesReturn', function (Builder $query) use ($transactionId, $excludeSalesReturnId) {
                $query->where('transaction_id', $transactionId)
                    ->where('status', 'completed');

                if ($excludeSalesReturnId) {
                    $query->where('id', '!=', $excludeSalesReturnId);
                }
            })
            ->groupBy('transaction_detail_id')
            ->pluck('total_amount', 'transaction_detail_id');
    }

    public function generateCode(?int $warehouseId = null): string
    {
        // Serie de devolución de la sucursal de la venta; sin sucursal, legado.
        if ($folio = app(DocumentSeriesService::class)->allocate('devolucion', $warehouseId)) {
            return $folio;
        }
        do {
            $code = 'SR-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
        } while (SalesReturn::where('code', $code)->exists());

        return $code;
    }

    public function ensureDraft(SalesReturn $salesReturn): void
    {
        if (! $salesReturn->isDraft()) {
            throw ValidationException::withMessages([
                'sales_return' => 'Una devolución de venta ya completada no se puede modificar.',
            ]);
        }
    }

    public function ensureSalesReturnTablesExist(): void
    {
        if (! Schema::hasTable('sales_returns') || ! Schema::hasTable('sales_return_items')) {
            abort(503, 'La función de devoluciones de venta aún no está lista. Ejecuta primero la migración de la base de datos.');
        }
    }

    public function auditPayload(SalesReturn $salesReturn): array
    {
        return [
            'code' => $salesReturn->code,
            'status' => $salesReturn->status?->value,
            'return_type' => $salesReturn->return_type?->value,
            'refund_amount' => (int) $salesReturn->refund_amount,
            'credited_amount' => (int) $salesReturn->credited_amount,
            'total_return_amount' => (int) $salesReturn->total_return_amount,
            'transaction_id' => (int) $salesReturn->transaction_id,
            'items_summary' => $salesReturn->items->map(fn (SalesReturnItem $item) => [
                'product_id' => $item->product_id,
                'product_title' => $item->product?->title,
                'qty_return' => (int) $item->qty_return,
                'subtotal_return' => (int) $item->subtotal,
                'restock_to_inventory' => (bool) $item->restock_to_inventory,
            ])->values()->all(),
        ];
    }
}
