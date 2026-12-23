<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Models\ProductWarehouse;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockTransferService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly OutletAccessService $outletAccessService,
        private readonly StockMutationService $stockMutationService
    ) {}

    public function generateDocumentNumber(?int $warehouseId = null): string
    {
        // Serie de traspaso de la sucursal origen; sin sucursal, legado.
        if ($folio = app(DocumentSeriesService::class)->allocate('traspaso', $warehouseId)) {
            return $folio;
        }
        $prefix = 'ST-'.now()->format('Ymd').'-';
        $last = StockTransfer::where('document_number', 'like', $prefix.'%')
            ->orderByDesc('document_number')
            ->value('document_number');

        $next = $last ? (int) Str::afterLast($last, '-') + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function createDraft(array $data, array $items, int $userId): StockTransfer
    {
        $this->ensureWarehouseAccess($userId, $data['source_warehouse_id']);
        $this->ensureWarehouseAccess($userId, $data['destination_warehouse_id']);

        if ($data['source_warehouse_id'] === $data['destination_warehouse_id']) {
            throw ValidationException::withMessages([
                'destination_warehouse_id' => 'El almacén de origen y el de destino deben ser diferentes.',
            ]);
        }

        // ponytail: retry only on document_number unique collisions (concurrent drafts pick the same next number)
        return retry(3, function () use ($data, $items, $userId) {
            return DB::transaction(function () use ($data, $items, $userId) {
                $transfer = StockTransfer::create([
                    'source_warehouse_id' => $data['source_warehouse_id'],
                    'destination_warehouse_id' => $data['destination_warehouse_id'],
                    'document_number' => $data['document_number'] ?? $this->generateDocumentNumber($data['source_warehouse_id'] ?? null),
                    'status' => 'draft',
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $userId,
                ]);

                foreach ($items as $item) {
                    StockTransferItem::create([
                        'stock_transfer_id' => $transfer->id,
                        'product_id' => $item['product_id'],
                        'qty' => $item['qty'],
                    ]);
                }

                $this->auditLogService->log(
                    event: 'stock_transfer.created',
                    module: 'stock',
                    auditable: $transfer,
                    description: 'Traspaso de existencia '.$transfer->document_number.' se creó.',
                    after: [
                        'document_number' => $transfer->document_number,
                        'source_warehouse_id' => $transfer->source_warehouse_id,
                        'destination_warehouse_id' => $transfer->destination_warehouse_id,
                        'status' => 'draft',
                        'total_items' => count($items),
                    ],
                    meta: ['stock_transfer_id' => $transfer->id],
                );

                return $transfer;
            });
        }, 0, function ($e) {
            return $e instanceof QueryException && str_contains($e->getMessage(), 'document_number');
        });
    }

    public function send(StockTransfer $transfer, int $userId): void
    {
        DB::transaction(function () use ($transfer, $userId) {
            // ponytail: lock the transfer row and re-check status inside the transaction (prevents double-send / send-after-cancel races)
            $transfer = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            $this->ensureWarehouseAccess($userId, $transfer->source_warehouse_id);

            if (! $transfer->isDraft()) {
                throw ValidationException::withMessages([
                    'transfer' => 'Solo se pueden enviar traspasos en estatus borrador.',
                ]);
            }

            $transfer->load('items.product');
            $before = $transfer->replicate();

            // Validate stock availability and decrement source warehouse stock (locked rows)
            foreach ($transfer->items as $item) {
                $pw = ProductWarehouse::where([
                    'product_id' => $item->product_id,
                    'warehouse_id' => $transfer->source_warehouse_id,
                ])->lockForUpdate()->first();

                $available = $pw ? (int) $pw->stock : 0;
                if ($available < $item->qty) {
                    throw ValidationException::withMessages([
                        'transfer' => "Existencia {$item->product->title} es insuficiente en almacén de origen (disponible: {$available}).",
                    ]);
                }

                $stockAfter = $available - $item->qty;
                if ($pw) {
                    $pw->decrement('stock', $item->qty);
                }
                $item->product->decrement('stock', $item->qty);

                $this->stockMutationService->recordMutation(
                    product: $item->product,
                    warehouseId: $transfer->source_warehouse_id,
                    referenceType: 'stock_transfer',
                    referenceId: $transfer->id,
                    mutationType: 'out',
                    qty: $item->qty,
                    stockBefore: $available,
                    stockAfter: $stockAfter,
                    notes: 'Traspaso a '.$transfer->destinationWarehouse->code,
                    userId: $userId,
                );
            }

            $transfer->update([
                'status' => 'in_transit',
            ]);

            $this->auditLogService->log(
                event: 'stock_transfer.sent',
                module: 'stock',
                auditable: $transfer,
                description: 'Traspaso de existencia '.$transfer->document_number.' se envió.',
                before: ['status' => $before->status?->value],
                after: ['status' => 'in_transit'],
                meta: ['stock_transfer_id' => $transfer->id],
            );
        });
    }

    public function receive(StockTransfer $transfer, int $userId, ?array $counts=null): void
    {
        DB::transaction(function () use ($transfer, $userId, $counts) {
            // ponytail: lock the transfer row and re-check status inside the transaction (prevents double-receive)
            $transfer = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            $this->ensureWarehouseAccess($userId, $transfer->destination_warehouse_id);

            if (! $transfer->isInTransit()) {
                throw ValidationException::withMessages([
                    'transfer' => 'Solo se pueden recibir traspasos en estatus en tránsito.',
                ]);
            }

            $transfer->load('items.product');
            $before = $transfer->replicate();

            $hasDifference=false;
            foreach ($transfer->items as $item) {
                $receivedQty=$counts===null?(int)$item->qty:(int)($counts[$item->id]??$counts[$item->product_id]??0);
                if($receivedQty<0||$receivedQty>(int)$item->qty) throw ValidationException::withMessages(['items'=>'Cantidad recibida inválida.']);
                $item->forceFill(['received_qty'=>$receivedQty,'difference_reason'=>$receivedQty<(int)$item->qty?'Recepción parcial contada':null])->save();
                if($receivedQty<(int)$item->qty) $hasDifference=true;
                $item->qty=$receivedQty;
                $product = $item->product;
                $stockBefore = (int) $product->stock;

                // ponytail: firstOrCreate (NOT updateOrCreate with stock=0, which would reset an existing row)
                ProductWarehouse::firstOrCreate(
                    ['product_id' => $item->product_id, 'warehouse_id' => $transfer->destination_warehouse_id],
                    ['stock' => 0]
                )->increment('stock', $item->qty);

                $product->increment('stock', $item->qty);

                $this->stockMutationService->recordMutation(
                    product: $product,
                    warehouseId: $transfer->destination_warehouse_id,
                    referenceType: 'stock_transfer',
                    referenceId: $transfer->id,
                    mutationType: 'in',
                    qty: $item->qty,
                    stockBefore: $stockBefore,
                    stockAfter: (int) $product->stock,
                    notes: 'Traspaso desde '.$transfer->sourceWarehouse->code,
                    userId: $userId,
                );
            }

            $transfer->forceFill(['status'=>$hasDifference?'in_transit':'completed','completed_at'=>$hasDifference?null:now(),'received_by'=>$userId,'discrepancy_status'=>$hasDifference?'partial_received':null])->save();

            $this->auditLogService->log(
                event: 'stock_transfer.received',
                module: 'stock',
                auditable: $transfer,
                description: 'Traspaso de existencia '.$transfer->document_number.' se recibió.',
                before: ['status' => $before->status?->value],
                after: ['status' => 'completed'],
                meta: ['stock_transfer_id' => $transfer->id],
            );
        });
    }

    public function cancel(StockTransfer $transfer, int $userId): void
    {
        DB::transaction(function () use ($transfer, $userId) {
            // ponytail: lock the transfer row and re-check status inside the transaction (prevents cancel-after-complete races)
            $transfer = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            $this->ensureWarehouseAccess($userId, $transfer->source_warehouse_id);

            if (! in_array($transfer->status, [DocumentStatus::Draft, DocumentStatus::InTransit], true)) {
                throw ValidationException::withMessages([
                    'transfer' => 'Solo se pueden cancelar traspasos en borrador o en tránsito.',
                ]);
            }

            $before = $transfer->replicate();
            $returnStock = $transfer->isInTransit();

            // If sent but not received, return stock to source
            if ($returnStock) {
                $transfer->load('items.product');

                foreach ($transfer->items as $item) {
                    $product = $item->product;

                    // ponytail: firstOrCreate (NOT updateOrCreate with stock=0, which would reset an existing row)
                    ProductWarehouse::firstOrCreate(
                        ['product_id' => $item->product_id, 'warehouse_id' => $transfer->source_warehouse_id],
                        ['stock' => 0]
                    )->increment('stock', $item->qty);

                    $product->increment('stock', $item->qty);
                }
            }

            $transfer->update(['status' => 'cancelled']);

            $this->auditLogService->log(
                event: 'stock_transfer.cancelled',
                module: 'stock',
                auditable: $transfer,
                description: 'Traspaso de existencia '.$transfer->document_number.' se canceló.'.($returnStock ? ' La existencia se devolvió al almacén de origen.' : ''),
                before: ['status' => $before->status?->value],
                after: ['status' => 'cancelled'],
                meta: ['stock_transfer_id' => $transfer->id],
            );
        });
    }

    private function ensureWarehouseAccess(int $userId, int $warehouseId): void
    {
        $user = User::findOrFail($userId);
        $warehouse = Warehouse::findOrFail($warehouseId);

        abort_unless($this->outletAccessService->canUseWarehouse($user, $warehouse), 403);
    }
}
