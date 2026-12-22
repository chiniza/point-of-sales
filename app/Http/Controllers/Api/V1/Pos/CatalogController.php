<?php

namespace App\Http\Controllers\Api\V1\Pos;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\ScanProductRequest;
use App\Http\Resources\ProductResource;
use App\Http\Traits\ApiResponder;
use App\Models\Product;
use App\Services\CashierShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    use ApiResponder;

    public function __construct(
        private readonly CashierShiftService $cashierShiftService,
    ) {}

    public function products(Request $request): JsonResponse
    {
        $shift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);
        $warehouseId = $shift?->warehouse_id;

        $products = Product::query()
            ->with(['category'])
            ->when($warehouseId, function ($q) use ($warehouseId) {
                $q->where(function ($sub) use ($warehouseId) {
                    $sub->where('track_stock', false)
                        ->orWhereHas('warehouses', fn ($w) => $w->where('product_warehouse.warehouse_id', $warehouseId)
                            ->where('product_warehouse.stock', '>', 0));
                });
            }, function ($q) {
                $q->where(fn ($sub) => $sub->where('track_stock', false)->orWhere('stock', '>', 0));
            })
            ->when(trim($request->string('search')->toString()), function ($q, $search) {
                // Parcial por nombre, EAN (barcode) o SKU; el código exacto
                // (EAN primero, luego SKU) va antes que los parciales para
                // que no quede fuera de la primera página.
                $q->where(function ($sub) use ($search) {
                    $sub->where('title', 'like', "%{$search}%")
                        ->orWhere('barcode', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%");
                })->orderByRaw(
                    'CASE WHEN LOWER(barcode) = ? THEN 0 WHEN LOWER(sku) = ? THEN 1 ELSE 2 END',
                    [strtolower($search), strtolower($search)]
                );
            })
            ->when($request->integer('category_id'), fn ($q, $id) => $q->where('category_id', $id))
            ->latest()
            ->paginate($this->perPage());

        $products->through(function (Product $product) use ($warehouseId) {
            $data = (new ProductResource($product))->resolve();
            $data['stock'] = $warehouseId
                ? (int) ($product->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
                : (int) $product->stock;

            return $data;
        });

        return $this->paginated($products);
    }

    public function scan(ScanProductRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $shift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);
        $warehouseId = $shift?->warehouse_id;

        // Código exacto del escáner o tecleado: EAN (barcode) o SKU, en el
        // mismo campo `barcode` por compatibilidad con el cliente móvil.
        // El EAN gana si el código es SKU de otro producto.
        $code = strtolower(trim($validated['barcode']));
        $product = Product::where(function ($q) use ($code) {
            $q->whereRaw('LOWER(barcode) = ?', [$code])
                ->orWhereRaw('LOWER(sku) = ?', [$code]);
        })
            ->when($warehouseId, fn ($q) => $q->whereHas('warehouses', fn ($w) => $w->where('product_warehouse.warehouse_id', $warehouseId)))
            ->orderByRaw('CASE WHEN LOWER(barcode) = ? THEN 0 ELSE 1 END', [$code])
            ->first();

        if (! $product) {
            return $this->notFound('No se encontró un producto con ese código de barras o SKU.');
        }

        $stock = $warehouseId
            ? (int) ($product->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
            : (int) $product->stock;

        $data = (new ProductResource($product->load(['category'])))->resolve();
        $data['stock'] = $stock;
        $data['units'] = $product->units()->get()->map(fn ($u) => [
            'id' => $u->id,
            'name' => $u->name,
            'conversion_factor' => (float) $u->pivot->conversion_factor,
        ]);

        return $this->ok($data, 'Producto encontrado');
    }
}
