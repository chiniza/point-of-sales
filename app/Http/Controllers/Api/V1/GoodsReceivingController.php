<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DocumentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\GoodsReceiving\StoreGoodsReceivingRequest;
use App\Http\Traits\ApiResponder;
use App\Models\GoodsReceiving;
use App\Models\PurchaseOrder;
use App\Models\Warehouse;
use App\Queries\GoodsReceivings\GoodsReceivingQuery;
use App\Services\GoodsReceivingService;
use App\Services\OutletAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoodsReceivingController extends Controller
{
    use ApiResponder;

    public function __construct(
        private readonly GoodsReceivingService $goodsReceivingService,
        private readonly OutletAccessService $outletAccessService,
        private readonly GoodsReceivingQuery $goodsReceivingQuery,
    ) {}

    /**
     * GET /api/v1/goods-receivings
     * Paginated goods receiving list with filters.
     */
    public function listReceivings(Request $request): JsonResponse
    {
        $filters = [
            'search' => $request->input('search'),
            'purchase_order_id' => $request->input('purchase_order_id'),
        ];

        $receivings = $this->goodsReceivingQuery
            ->paginate($request->user(), $filters, $this->perPage());

        return $this->paginated($receivings);
    }

    /**
     * GET /api/v1/goods-receivings/create
     * List of receivable POs (ordered/partial_received) for creating a receiving.
     */
    public function createData(Request $request): JsonResponse
    {
        $purchaseOrderId = $request->input('purchase_order_id');

        return $this->ok($this->goodsReceivingQuery->createData($request->user(), $purchaseOrderId ? (int) $purchaseOrderId : null));
    }

    /**
     * POST /api/v1/goods-receivings
     * Record goods receiving for a purchase order.
     */
    public function storeReceiving(StoreGoodsReceivingRequest $request): JsonResponse
    {
        $data = $request->validated();

        $order = PurchaseOrder::with('items')->findOrFail($data['purchase_order_id']);

        if ($order->warehouse_id) {
            $warehouse = Warehouse::findOrFail($order->warehouse_id);
            abort_unless($this->outletAccessService->canUseWarehouse($request->user(), $warehouse), 403);
        }

        if (! in_array($order->status, [DocumentStatus::Ordered, DocumentStatus::PartialReceived], true)) {
            return $this->error('Solo se pueden recibir órdenes de compra en estatus pedida/parcial.', 422);
        }

        $seen = [];
        foreach ($data['items'] as $item) {
            if (in_array($item['purchase_order_item_id'], $seen)) {
                return $this->error('Artículo de la orden de compra duplicado en una misma recepción.', 422);
            }
            $seen[] = $item['purchase_order_item_id'];

            $poItem = $order->items->firstWhere('id', $item['purchase_order_item_id']);
            if (! $poItem) {
                return $this->error('Artículo no encontrado en la orden de compra.', 422);
            }
            $outstanding = $poItem->qty_ordered - $poItem->qty_received;
            if ($item['qty_received'] > $outstanding) {
                return $this->error("La cantidad recibida supera el saldo del artículo {$poItem->product_id}.", 422);
            }
        }

        $receiving = $this->goodsReceivingService->receive(
            order: $order,
            items: $data['items'],
            notes: $data['notes'] ?? null,
            userId: $request->user()->id,
        );

        return $this->created($this->goodsReceivingQuery->receivingDetail($receiving), 'Recepción de mercancía se registró correctamente.');
    }

    /**
     * GET /api/v1/goods-receivings/{goodsReceiving}
     * Receiving detail.
     */
    public function showReceiving(GoodsReceiving $goodsReceiving): JsonResponse
    {
        $this->goodsReceivingQuery->ensureCanView(request()->user(), $goodsReceiving);

        return $this->ok($this->goodsReceivingQuery->receivingDetail($goodsReceiving));
    }
}
