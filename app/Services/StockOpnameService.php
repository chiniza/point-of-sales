<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockOpnameService
{
    public function __construct(
        private readonly StockMutationService $stockMutationService,
    ) {}

    public function generateCode(?int $warehouseId = null): string
    {
        // Serie de conteo (opname) de la sucursal; sin sucursal, legado.
        if ($folio = app(DocumentSeriesService::class)->allocate('opname', $warehouseId)) {
            return $folio;
        }
        do {
            $code = 'SO-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
        } while (StockOpname::where('code', $code)->exists());

        return $code;
    }

    /** Trampas rotadas: cero en almacén, sin repetir las de los últimos 4 conteos de esa sucursal. */
    public function addRotatingTraps(StockOpname $o,int $count=2,int $recentCounts=4): int {
        if(!$o->warehouse_id||!$o->blind_count) return 0;
        $recentIds=StockOpname::where('warehouse_id',$o->warehouse_id)->whereKeyNot($o->id)->latest('id')->limit($recentCounts)->pluck('id');
        $recentTraps=StockOpnameItem::whereIn('stock_opname_id',$recentIds)->where('is_trap',true)->pluck('product_id');
        $existing=$o->items()->pluck('product_id');
        $products=Product::query()->whereNotIn('id',$recentTraps)->whereNotIn('id',$existing)
          ->where(function($q)use($o){$q->whereDoesntHave('warehouses',fn($w)=>$w->where('warehouse_id',$o->warehouse_id))->orWhereHas('warehouses',fn($w)=>$w->where('warehouse_id',$o->warehouse_id)->where('product_warehouse.stock',0));})
          ->inRandomOrder()->limit($count)->get();
        foreach($products as $product) $o->items()->create(['product_id'=>$product->id,'system_stock'=>0,'is_trap'=>true]);
        return $products->count();
    }
    public function ensureDraft(StockOpname $stockOpname): void
    {
        if (! $stockOpname->isDraft()) {
            throw ValidationException::withMessages([
                'stock_opname' => 'Una sesión de inventario físico ya finalizada no se puede modificar.',
            ]);
        }
    }

    public function ensureItemBelongsToOpname(StockOpname $stockOpname, StockOpnameItem $item): void
    {
        if ($item->stock_opname_id !== $stockOpname->id) {
            abort(404);
        }
    }

    public function systemStockFor(Product $product, ?int $warehouseId): int
    {
        if (! $warehouseId) {
            return 0;
        }

        $warehouse = $product->warehouses()->where('warehouse_id', $warehouseId)->first();

        return (int) ($warehouse?->pivot->stock ?? 0);
    }

    public function ensureAdjustmentReasons(StockOpname $stockOpname): void
    {
        foreach ($stockOpname->items as $item) {
            if ($item->difference !== null && $item->difference !== 0 && blank($item->adjustment_reason)) {
                throw ValidationException::withMessages([
                    'finalize' => 'Todavía hay artículos con diferencia sin motivo del ajuste.',
                ]);
            }
        }
    }

    public function applyItemAdjustment(StockOpname $stockOpname, StockOpnameItem $item, ?int $userId): void
    {
        if ($item->physical_stock === null) {
            return;
        }

        $product = $item->product()->lockForUpdate()->first();

        if (! $product) {
            return;
        }

        $stockAfter = (int) $item->physical_stock;

        if ($stockOpname->warehouse_id) {
            $before = ProductWarehouse::where([
                'product_id' => $product->id,
                'warehouse_id' => $stockOpname->warehouse_id,
            ])->lockForUpdate()->first();

            $stockBefore = (int) ($before?->stock ?? 0);

            ProductWarehouse::updateOrCreate(
                ['product_id' => $product->id, 'warehouse_id' => $stockOpname->warehouse_id],
                ['stock' => $stockAfter]
            );

            $product->update(['stock' => $product->stockTotal()]);
        } else {
            $stockBefore = (int) $product->stock;
            $product->update(['stock' => $stockAfter]);
        }

        $this->stockMutationService->recordStockOpnameAdjustment(
            product: $product,
            stockOpname: $stockOpname,
            stockBefore: $stockBefore,
            stockAfter: $stockAfter,
            reason: $item->adjustment_reason,
            userId: $userId,
        );
    }

    public function auditMeta(StockOpname $stockOpname): array
    {
        return [
            'code' => $stockOpname->code,
            'notes' => $stockOpname->notes,
            'items' => $stockOpname->items->map(fn (StockOpnameItem $item) => [
                'product_id' => $item->product_id,
                'product_title' => $item->product?->title,
                'stock_before' => (int) $item->system_stock,
                'stock_after' => $item->physical_stock !== null ? (int) $item->physical_stock : null,
                'difference' => $item->difference !== null ? (int) $item->difference : null,
                'reason' => $item->adjustment_reason,
                'reference' => $stockOpname->code,
            ])->values()->all(),
        ];
    }
}
