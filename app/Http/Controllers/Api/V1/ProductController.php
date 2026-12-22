<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Product\Api\StoreProductRequest;
use App\Http\Requests\Product\Api\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Http\Traits\ApiResponder;
use App\Models\Brand;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\OutletAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    use ApiResponder;

    public function __construct(
        private readonly OutletAccessService $outletAccessService
    ) {}

    /**
     * GET /api/v1/products
     * List products with optional search, category filter, pagination (per_page).
     */
    public function index(Request $request): JsonResponse
    {
        $warehouseIds = $this->outletAccessService->warehousesFor($request->user())->pluck('id');
        $products = Product::query()
            ->with([
                'category',
                'supplier:id,name',
                'brand:id,name',
                'priceListItems.priceList:id,name,slug,is_active',
                'warehouses' => fn ($query) => $query->whereIn('warehouses.id', $warehouseIds),
            ])
            ->when($request->string('search')->toString(), function ($q, $search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('title', 'like', "%{$search}%")
                        ->orWhere('barcode', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%");
                });
            })
            ->when($request->integer('category_id'), function ($q, $categoryId) {
                $q->where('category_id', $categoryId);
            })
            ->when($request->integer('supplier_id'), function ($q, $supplierId) {
                $q->where('supplier_id', $supplierId);
            })
            ->when($request->integer('brand_id'), function ($q, $brandId) {
                $q->where('brand_id', $brandId);
            })
            ->latest()
            ->paginate($this->perPage());

        return $this->paginated($products, ProductResource::collection($products));
    }

    /**
     * POST /api/v1/products
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $priceListPrices = $validated['price_list_prices'] ?? null;
        unset($validated['price_list_prices'], $validated['warehouse_id']);
        $validated = $this->resolveBrandName($validated);

        $product = Product::create([
            ...$validated,
            'sat_clave_prod_serv' => $validated['sat_clave_prod_serv'] ?? '01010101',
            'sat_clave_unidad' => strtoupper($validated['sat_clave_unidad'] ?? 'H87'),
            'sat_objeto_imp' => $validated['sat_objeto_imp'] ?? '02',
            'image' => $validated['image'] ?? '',
            'description' => $validated['description'] ?? '',
            'stock' => $validated['stock'] ?? 0,
            'min_stock' => $validated['min_stock'] ?? 0,
            'max_stock' => $validated['max_stock'] ?? 0,
            'tax_type' => $validated['tax_type'] ?? 'inclusive',
            'tax_rate' => $validated['tax_rate'] ?? 16.00,
            'is_composite' => $validated['is_composite'] ?? false,
        ]);

        // Attach to default warehouse (or first) if none given
        $warehouseId = $request->integer('warehouse_id');
        if ($warehouseId) {
            $warehouse = Warehouse::findOrFail($warehouseId);
            abort_unless($this->outletAccessService->canUseWarehouse($request->user(), $warehouse), 403);
            $product->warehouses()->syncWithoutDetaching([
                $warehouseId => ['stock' => $validated['stock'] ?? 0],
            ]);
        } else {
            $default = Warehouse::active()->orderBy('code')->first();
            if ($default && ! $this->outletAccessService->canUseWarehouse($request->user(), $default)) {
                $default = $this->outletAccessService->warehousesFor($request->user())->first();
            }
            if ($default) {
                $product->warehouses()->syncWithoutDetaching([
                    $default->id => ['stock' => $validated['stock'] ?? 0],
                ]);
            }
        }

        $this->syncPriceListPrices($priceListPrices, $product);

        return $this->created(new ProductResource($product->load(['category', 'supplier:id,name', 'brand:id,name', 'priceListItems.priceList:id,name,slug,is_active'])), 'Producto se creó correctamente');
    }

    /**
     * GET /api/v1/products/{product}
     */
    public function show(Request $request, Product $product): JsonResponse
    {
        $warehouseIds = $this->outletAccessService->warehousesFor($request->user())->pluck('id');
        $product->load([
            'category',
                'supplier:id,name', 'brand:id,name',
            'priceListItems.priceList:id,name,slug,is_active',
            'warehouses' => fn ($query) => $query->whereIn('warehouses.id', $warehouseIds),
        ]);

        return $this->ok(new ProductResource($product));
    }

    /**
     * PUT/PATCH /api/v1/products/{product}
     */
    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $validated = $request->validated();
        $priceListPrices = $validated['price_list_prices'] ?? null;
        unset($validated['price_list_prices']);
        $validated = $this->resolveBrandName($validated);
        if (isset($validated['sat_clave_unidad'])) {
            $validated['sat_clave_unidad'] = strtoupper($validated['sat_clave_unidad']);
        }

        $product->update($validated);
        $this->syncPriceListPrices($priceListPrices, $product);

        return $this->ok(new ProductResource($product->load(['category', 'supplier:id,name', 'brand:id,name', 'priceListItems.priceList:id,name,slug,is_active'])), 'Producto se actualizó correctamente');
    }

    /**
     * DELETE /api/v1/products/{product}
     */
    public function destroy(Request $request, Product $product): JsonResponse
    {
        $product->delete();

        return $this->noContent();
    }

    /**
     * Precios por lista, misma semántica que el formulario web:
     * mapa {price_list_id: precio|null}; null borra el renglón y solo
     * aplican listas activas. Sin la llave no se toca nada.
     */
    private function resolveBrandName(array $validated): array
    {
        if (! empty($validated['brand_name'])) {
            $validated['brand_id'] = Brand::firstOrCreate(['name' => trim($validated['brand_name'])])->id;
        }
        unset($validated['brand_name']);

        return $validated;
    }

    private function syncPriceListPrices(?array $prices, Product $product): void
    {
        if ($prices === null) {
            return;
        }
        $activeIds = PriceList::active()->pluck('id')->map(fn ($id) => (string) $id)->all();
        foreach ($prices as $listId => $price) {
            if (! in_array((string) $listId, $activeIds, true)) {
                continue;
            }
            if ($price === null || $price === '') {
                PriceListItem::where('price_list_id', $listId)->where('product_id', $product->id)->delete();
            } else {
                PriceListItem::updateOrCreate(
                    ['price_list_id' => $listId, 'product_id' => $product->id],
                    ['price' => (int) $price]
                );
            }
        }
    }
}
