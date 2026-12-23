<?php

namespace App\Services;

use App\Events\StockMutated;
use App\Models\GoodsReceiving;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\StockMutation;
use App\Models\StockOpname;
use App\Models\SupplierReturn;

class StockMutationService
{
    public function __construct(
        private readonly AuditLogService $auditLogService
    ) {}

    public function recordMutation(
        Product $product,
        ?int $warehouseId,
        string $referenceType,
        ?int $referenceId,
        string $mutationType,
        int $qty,
        int $stockBefore,
        int $stockAfter,
        ?string $notes = null,
        ?int $userId = null, ?int $batchId = null, ?string $reasonCode = null
    ): StockMutation {
        $mutation = StockMutation::create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouseId,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'mutation_type' => $mutationType,
            'qty' => $qty,
            'stock_before' => $stockBefore,
            'stock_after' => $stockAfter,
            'notes' => $notes,
            'created_by' => $userId,
            'product_batch_id' => $batchId,
            'unit_cost_cents' => (int) round(((float) $product->buy_price) * 100),
            'value_cents' => (int) round(((float) $product->buy_price) * 100) * ($stockAfter - $stockBefore),
            'reason_code' => $reasonCode ?: $mutationType,
        ]);

        StockMutated::dispatch($mutation);

        return $mutation;
    }

    public function recordInitialStock(Product $product, ?int $userId = null, ?int $warehouseId = null): ?StockMutation
    {
        $initialStock = (int) $product->stock;

        if ($initialStock <= 0) {
            return null;
        }

        $mutation = $this->recordMutation(
            product: $product,
            warehouseId: $warehouseId,
            referenceType: 'product_create',
            referenceId: $product->id,
            mutationType: 'in',
            qty: $initialStock,
            stockBefore: 0,
            stockAfter: $initialStock,
            notes: 'Existencia inicial al crear el producto.',
            userId: $userId,
        );

        $this->auditLogService->log(
            event: 'stock.adjusted',
            module: 'stock',
            auditable: $product,
            description: 'Existencia inicial del producto registrada.',
            before: [
                'product_id' => $product->id,
                'stock_before' => 0,
                'stock_after' => 0,
                'difference' => 0,
                'reason' => 'Existencia inicial al crear el producto.',
                'reference' => 'product:'.$product->id,
            ],
            after: [
                'product_id' => $product->id,
                'stock_before' => 0,
                'stock_after' => $initialStock,
                'difference' => $initialStock,
                'reason' => 'Existencia inicial al crear el producto.',
                'reference' => 'product:'.$product->id,
            ],
            meta: [
                'stock_mutation_id' => $mutation->id,
                'reference_type' => $mutation->reference_type,
                'reference_id' => $mutation->reference_id,
                'mutation_type' => $mutation->mutation_type,
                'qty' => (int) $mutation->qty,
            ],
        );

        return $mutation;
    }

    public function recordStockOpnameAdjustment(
        Product $product,
        StockOpname $stockOpname,
        int $stockBefore,
        int $stockAfter,
        ?string $reason,
        ?int $userId = null
    ): ?StockMutation {
        if ($stockBefore === $stockAfter) {
            return null;
        }

        $mutation = $this->recordMutation(
            product: $product,
            warehouseId: $stockOpname->warehouse_id,
            referenceType: 'stock_opname',
            referenceId: $stockOpname->id,
            mutationType: 'adjustment',
            qty: abs($stockAfter - $stockBefore),
            stockBefore: $stockBefore,
            stockAfter: $stockAfter,
            notes: $reason ?: 'Ajuste por inventario físico.',
            userId: $userId,
        );

        $this->auditLogService->log(
            event: 'stock.adjusted',
            module: 'stock',
            auditable: $product,
            description: 'La existencia del producto se ajustó mediante inventario físico.',
            before: [
                'product_id' => $product->id,
                'stock_before' => $stockBefore,
                'stock_after' => $stockBefore,
                'difference' => 0,
                'reason' => $reason,
                'reference' => $stockOpname->code,
            ],
            after: [
                'product_id' => $product->id,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'difference' => $stockAfter - $stockBefore,
                'reason' => $reason ?: 'Ajuste por inventario físico.',
                'reference' => $stockOpname->code,
            ],
            meta: [
                'stock_mutation_id' => $mutation->id,
                'stock_opname_id' => $stockOpname->id,
                'stock_opname_code' => $stockOpname->code,
                'mutation_type' => $mutation->mutation_type,
                'qty' => (int) $mutation->qty,
            ],
        );

        return $mutation;
    }

    public function recordSalesReturnRestock(
        Product $product,
        SalesReturn $salesReturn,
        int $stockBefore,
        int $stockAfter,
        ?string $reason,
        ?int $userId = null
    ): ?StockMutation {
        if ($stockBefore === $stockAfter) {
            return null;
        }

        $mutation = $this->recordMutation(
            product: $product,
            warehouseId: $salesReturn->warehouse_id ?: $salesReturn->transaction?->warehouse_id,
            referenceType: 'sales_return',
            referenceId: $salesReturn->id,
            mutationType: 'in',
            qty: abs($stockAfter - $stockBefore),
            stockBefore: $stockBefore,
            stockAfter: $stockAfter,
            notes: $reason ?: 'Reposición por devolución de venta.',
            userId: $userId,
        );

        $this->auditLogService->log(
            event: 'stock.adjusted',
            module: 'stock',
            auditable: $product,
            description: 'La existencia del producto aumentó por la reposición de la devolución de venta.',
            before: [
                'product_id' => $product->id,
                'stock_before' => $stockBefore,
                'stock_after' => $stockBefore,
                'difference' => 0,
                'reason' => $reason,
                'reference' => $salesReturn->code,
            ],
            after: [
                'product_id' => $product->id,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'difference' => $stockAfter - $stockBefore,
                'reason' => $reason ?: 'Reposición por devolución de venta.',
                'reference' => $salesReturn->code,
            ],
            meta: [
                'stock_mutation_id' => $mutation->id,
                'sales_return_id' => $salesReturn->id,
                'sales_return_code' => $salesReturn->code,
                'mutation_type' => $mutation->mutation_type,
                'qty' => (int) $mutation->qty,
            ],
        );

        return $mutation;
    }

    public function recordPurchaseInbound(
        Product $product,
        GoodsReceiving $goodsReceiving,
        int $qty,
        int $stockBefore,
        int $stockAfter,
        ?string $notes = null,
        ?int $userId = null
    ): StockMutation {
        $mutation = $this->recordMutation(
            product: $product,
            warehouseId: $goodsReceiving->warehouse_id,
            referenceType: 'goods_receiving',
            referenceId: $goodsReceiving->id,
            mutationType: 'in',
            qty: $qty,
            stockBefore: $stockBefore,
            stockAfter: $stockAfter,
            notes: $notes ?: 'Entrada de existencia por recepción de mercancía.',
            userId: $userId,
        );

        $this->auditLogService->log(
            event: 'stock.adjusted',
            module: 'stock',
            auditable: $product,
            description: 'Entrada de existencia por recepción de mercancía '.$goodsReceiving->document_number,
            before: [
                'product_id' => $product->id,
                'stock_before' => $stockBefore,
                'stock_after' => $stockBefore,
                'difference' => 0,
                'reference' => $goodsReceiving->document_number,
            ],
            after: [
                'product_id' => $product->id,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'difference' => $stockAfter - $stockBefore,
                'reference' => $goodsReceiving->document_number,
            ],
            meta: [
                'stock_mutation_id' => $mutation->id,
                'goods_receiving_id' => $goodsReceiving->id,
                'document_number' => $goodsReceiving->document_number,
                'mutation_type' => $mutation->mutation_type,
                'qty' => $qty,
            ],
        );

        return $mutation;
    }

    public function recordSupplierReturnOut(
        Product $product,
        SupplierReturn $supplierReturn,
        int $qty,
        int $stockBefore,
        int $stockAfter,
        ?string $notes = null,
        ?int $userId = null
    ): StockMutation {
        $mutation = $this->recordMutation(
            product: $product,
            warehouseId: $supplierReturn->warehouse_id,
            referenceType: 'supplier_return',
            referenceId: $supplierReturn->id,
            mutationType: 'out',
            qty: $qty,
            stockBefore: $stockBefore,
            stockAfter: $stockAfter,
            notes: $notes ?: 'Devolución de mercancía al proveedor.',
            userId: $userId,
        );

        $this->auditLogService->log(
            event: 'stock.adjusted',
            module: 'stock',
            auditable: $product,
            description: 'Salida de existencia por devolución a proveedor '.$supplierReturn->document_number,
            before: [
                'product_id' => $product->id,
                'stock_before' => $stockBefore,
                'stock_after' => $stockBefore,
                'difference' => 0,
                'reference' => $supplierReturn->document_number,
            ],
            after: [
                'product_id' => $product->id,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'difference' => $stockAfter - $stockBefore,
                'reference' => $supplierReturn->document_number,
            ],
            meta: [
                'stock_mutation_id' => $mutation->id,
                'supplier_return_id' => $supplierReturn->id,
                'document_number' => $supplierReturn->document_number,
                'mutation_type' => $mutation->mutation_type,
                'qty' => $qty,
            ],
        );

        return $mutation;
    }
}
