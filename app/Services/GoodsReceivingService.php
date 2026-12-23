<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Models\GoodsReceiving;
use App\Models\GoodsReceivingItem;
use App\Models\Payable;
use App\Models\ProductBatch;
use App\Models\ProductWarehouse;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GoodsReceivingService
{
    public function __construct(
        private readonly StockMutationService $stockMutationService,
        private readonly AuditLogService $auditLogService,
        private readonly OutletAccessService $outletAccessService
    ) {}

    public function generateDocumentNumber(?int $warehouseId = null): string
    {
        // Serie de entrada de la sucursal; sin sucursal, folio legado.
        if ($folio = app(DocumentSeriesService::class)->allocate('entrada', $warehouseId)) {
            return $folio;
        }
        $prefix = 'GR-'.now()->format('Ymd').'-';
        $last = GoodsReceiving::where('document_number', 'like', $prefix.'%')
            ->orderByDesc('document_number')
            ->value('document_number');

        $next = $last ? (int) Str::afterLast($last, '-') + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function receive(PurchaseOrder $order, array $items, ?string $notes, int $userId): GoodsReceiving
    {
        // ponytail: retry only on document_number unique collisions (concurrent receipts pick the same next number)
        return retry(3, function () use ($order, $items, $notes, $userId) {
            return DB::transaction(function () use ($order, $items, $notes, $userId) {
                // ponytail: lock the order + its items so concurrent receipts cannot double-consume the same PO item
                $order = PurchaseOrder::with('items.product')->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $user = User::findOrFail($userId);
                $warehouse = $order->warehouse_id ? Warehouse::findOrFail($order->warehouse_id) : null;
                abort_unless($this->outletAccessService->canUseWarehouse($user, $warehouse), 403);

                if (! in_array($order->status, [DocumentStatus::Ordered, DocumentStatus::PartialReceived], true)) {
                    throw ValidationException::withMessages([
                        'purchase_order_id' => 'Solo se pueden recibir órdenes de compra en estatus pedida/parcial.',
                    ]);
                }

                $receiving = GoodsReceiving::create([
                    'purchase_order_id' => $order->id,
                    'supplier_id' => $order->supplier_id,
                    'warehouse_id' => $order->warehouse_id,
                    'document_number' => $this->generateDocumentNumber($order->warehouse_id),
                    'notes' => $notes,
                    'received_by' => $userId,
                    'received_at' => now(),
                ]);

                foreach ($items as $item) {
                    $poItem = $order->items->firstWhere('id', $item['purchase_order_item_id']);
                    if (! $poItem) {
                        throw ValidationException::withMessages([
                            'items' => 'Artículo no encontrado en la orden de compra.',
                        ]);
                    }
                    $qtyReceived = (int) $item['qty_received'];

                    $outstanding = $poItem->qty_ordered - $poItem->qty_received;
                    if ($qtyReceived > $outstanding) {
                        throw ValidationException::withMessages([
                            'items' => "La cantidad recibida supera el saldo del artículo {$poItem->product_id}.",
                        ]);
                    }

                    GoodsReceivingItem::create([
                        'goods_receiving_id' => $receiving->id,
                        'purchase_order_item_id' => $poItem->id,
                        'product_id' => $poItem->product_id,
                        'qty_received' => $qtyReceived,
                        'notes' => $item['notes'] ?? null,
                    ]);

                    $poItem->increment('qty_received', $qtyReceived);

                    $product = $poItem->product;
                    $stockBefore = (int) $product->stock;
                    // Increment legacy stock
                    $product->increment('stock', $qtyReceived);
                    // Increment warehouse pivot stock
                    if ($order->warehouse_id) {
                        ProductWarehouse::firstOrCreate(
                            ['product_id' => $product->id, 'warehouse_id' => $order->warehouse_id],
                            ['stock' => 0]
                        )->increment('stock', $qtyReceived);
                    }

                    // Create batch record
                    if (! empty($item['batch_number']) && $order->warehouse_id) {
                        ProductBatch::create([
                            'product_id' => $product->id,
                            'warehouse_id' => $order->warehouse_id,
                            'batch_number' => $item['batch_number'],
                            'expired_at' => $item['expired_at'] ?? null,
                            'received_at' => now(),
                            'stock' => $qtyReceived,
                        ]);
                    }

                    $this->stockMutationService->recordPurchaseInbound(
                        product: $product,
                        goodsReceiving: $receiving,
                        qty: $qtyReceived,
                        stockBefore: $stockBefore,
                        stockAfter: (int) $product->stock,
                        notes: 'Recepción de la orden de compra '.$order->document_number,
                        userId: $userId,
                    );
                }

                $this->updateOrderStatus($order);

                if ($receiving->supplier_id) {
                    $this->createOrUpdatePayable($order, $receiving, $userId);
                }

                $this->auditLogService->log(
                    event: 'goods_receiving.created',
                    module: 'purchase',
                    auditable: $receiving,
                    description: 'Mercancía recibida de la orden de compra '.$order->document_number,
                    after: [
                        'document_number' => $receiving->document_number,
                        'purchase_order_id' => $order->id,
                        'total_items' => count($items),
                    ],
                    meta: ['goods_receiving_id' => $receiving->id],
                );

                return $receiving;
            });
        }, 0, function ($e) {
            return $e instanceof QueryException && str_contains($e->getMessage(), 'document_number');
        });
    }

    private function updateOrderStatus(PurchaseOrder $order): void
    {
        $allFullyReceived = $order->items()->whereColumn('qty_received', '<', 'qty_ordered')->doesntExist();

        $status = $allFullyReceived ? 'completed' : 'partial_received';
        $updates = ['status' => $status];

        if ($status === 'completed') {
            $updates['completed_at'] = now();
        }

        $order->update($updates);
    }

    private function createOrUpdatePayable(PurchaseOrder $order, GoodsReceiving $receiving, int $userId): void
    {
        $total = $receiving->items()->sum(\DB::raw('qty_received * (SELECT unit_price FROM purchase_order_items WHERE id = goods_receiving_items.purchase_order_item_id)'));

        if ($total <= 0) {
            $total = $order->items()->sum(\DB::raw('qty_ordered * unit_price'));
        }

        $payable = Payable::where('purchase_order_id', $order->id)->lockForUpdate()->first();
        $receivedTotal = $order->items()->sum(\DB::raw('qty_received * unit_price'));
        if (! $payable) {
            $payable = Payable::create(['purchase_order_id'=>$order->id,'supplier_id'=>$order->supplier_id,'warehouse_id'=>$order->warehouse_id,'document_number'=>$receiving->document_number,'total'=>$receivedTotal,'paid'=>0,'due_date'=>now()->addDays(30),'status'=>'unpaid','match_status'=>'pending_invoice','note'=>'Automática por recepción de la orden de compra '.$order->document_number]);
        } else {
            $payable->forceFill(['total'=>max((float)$payable->total,(float)$receivedTotal),'status'=>(float)$payable->paid >= (float)$receivedTotal && $receivedTotal>0 ? 'paid' : ((float)$payable->paid>0?'partial':'unpaid')])->save();
        }

        if ($payable->wasRecentlyCreated) {
            $this->auditLogService->log(
                event: 'payable.created_from_receiving',
                module: 'payable',
                auditable: $payable,
                description: 'Cuenta por pagar automática por recepción de la orden de compra '.$order->document_number,
                after: [
                    'payable_id' => $payable->id,
                    'supplier_id' => $payable->supplier_id,
                    'total' => $payable->total,
                    'document_number' => $payable->document_number,
                    'purchase_order_id' => $order->id,
                ],
                meta: ['goods_receiving_id' => $receiving->id],
            );
        }
    }
}
