<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Models\Category;
use App\Models\ModifierGroup;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use App\Services\ImageUploadService;
use App\Services\ModifierService;
use App\Services\OutletAccessService;
use App\Services\StockMutationService;
use App\Support\Appearance\Appearance;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ProductController extends Controller
{
    public function __construct(
        private readonly StockMutationService $stockMutationService,
        private readonly AuditLogService $auditLogService,
        private readonly OutletAccessService $outletAccessService,
        private readonly ModifierService $modifierService,
        private readonly ImageUploadService $imageUploadService,
    ) {}

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function index(Request $request)
    {
        $products = Product::when($request->search, function ($products, $search) {
            $products = $products->where('title', 'like', '%'.$search.'%');
        })->with(['category', 'supplier:id,name'])->latest()->paginate($this->perPage())->withQueryString();

        $warehouses = $this->outletAccessService->warehousesFor($request->user());

        return Inertia::render(Appearance::page($request->user(), 'Dashboard/Products/Index'), [
            'products' => $products,
            'warehouses' => $warehouses,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return Response
     */
    public function create()
    {
        // get categories
        $categories = Category::all();

        // get non-composite products for composite component selection
        $products = Product::where('is_composite', false)
            ->orderBy('title')
            ->get(['id', 'title', 'sell_price', 'is_composite']);

        // return inertia
        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/Products/Create'), [
            'categories' => $categories,
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'products' => $products,
            'units' => Unit::orderBy('code')->get(['id', 'code', 'symbol']),
            'modifierGroups' => ModifierGroup::with('modifiers')->orderBy('name')->get(),
            'priceLists' => PriceList::active()->orderBy('priority')->orderBy('name')->get(['id', 'name', 'slug']),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return Response
     */
    public function store(StoreProductRequest $request)
    {
        $imagePath = $request->file('image')
            ? basename($this->imageUploadService->store($request->file('image'), 'products'))
            : null;

        // create product
        $product = Product::create([
            'image' => $imagePath,
            'barcode' => $request->barcode,
            'sku' => $request->sku,
            'title' => $request->title,
            'description' => $request->description,
            'category_id' => $request->category_id,
            'supplier_id' => $this->resolveSupplierId($request),
            'buy_price' => $request->buy_price,
            'sell_price' => $request->sell_price,
            'stock' => $request->stock,
            'min_stock' => $request->min_stock ?? 0,
            'max_stock' => $request->max_stock ?? 0,
            'tax_type' => $request->input('tax_type', 'inclusive'),
            'tax_rate' => $request->input('tax_rate', 16.00),
            'sat_clave_prod_serv' => $request->input('sat_clave_prod_serv') ?: '01010101',
            'sat_clave_unidad' => strtoupper($request->input('sat_clave_unidad') ?: 'H87'),
            'sat_objeto_imp' => $request->input('sat_objeto_imp') ?: '02',
            'is_composite' => $request->boolean('is_composite'),
            'track_stock' => $request->boolean('track_stock', true),
        ]);

        if ($request->boolean('is_composite')) {
            $this->validateComponentProducts($request);
            $this->syncComponents($product, $request->input('components'));
        } else {
            $this->syncUnits($product, $request->input('units'));

            // ponytail: keep global products.stock and per-warehouse pivot in sync; PUSAT (first active main) is the default warehouse
            $warehouse = Warehouse::find($request->warehouse_id)
                ?? Warehouse::active()->where('type', 'main')->orderBy('sort_order')->orderBy('code')->first()
                ?? Warehouse::active()->orderBy('sort_order')->orderBy('code')->first();

            abort_unless($this->outletAccessService->canUseWarehouse($request->user(), $warehouse), 403);

            if ($warehouse) {
                ProductWarehouse::updateOrCreate(
                    ['product_id' => $product->id, 'warehouse_id' => $warehouse->id],
                    ['stock' => (int) $request->stock]
                );
            }

            $this->stockMutationService->recordInitialStock($product, $request->user()?->id, $warehouse?->id);
        }

        $this->syncModifiers($request, $product);
        $this->syncPriceListPrices($request, $product);

        $this->auditLogService->log(
            event: 'product.created',
            module: 'products',
            auditable: $product,
            description: 'Producto nuevo creado.',
            after: $this->productAuditPayload($product->fresh())
        );

        // redirect
        return to_route('products.index');
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function edit(Product $product)
    {
        // get categories
        $categories = Category::all();

        // get non-composite products for composite component selection
        $products = Product::where('is_composite', false)
            ->where('id', '!=', $product->id)
            ->orderBy('title')
            ->get(['id', 'title', 'sell_price', 'is_composite']);

        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/Products/Edit'), [
            'product' => $product->load('components', 'units'),
            'categories' => $categories,
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'products' => $products,
            'units' => Unit::orderBy('code')->get(['id', 'code', 'symbol']),
            'modifierGroups' => ModifierGroup::with('modifiers')->orderBy('name')->get(),
            'productModifierGroups' => $product->modifierGroups()->pluck('modifier_groups.id'),
            'productModifierOverrides' => $product->modifierOverrides()->pluck('price_delta', 'modifier_id'),
            'priceLists' => PriceList::active()->orderBy('priority')->orderBy('name')->get(['id', 'name', 'slug']),
            'productPriceListPrices' => PriceListItem::where('product_id', $product->id)->pluck('price', 'price_list_id'),
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  int  $id
     * @return Response
     */
    public function update(UpdateProductRequest $request, Product $product)
    {
        $before = $this->productAuditPayload($product);

        if ($request->boolean('is_composite')) {
            $this->validateComponentProducts($request, $product);
        } elseif ($product->is_composite && $product->components()->exists()) {
            return back()->withErrors([
                'components' => 'El producto compuesto debe tener al menos un componente.',
            ]);
        }

        // check image update
        if ($request->file('image')) {

            // remove old image
            Storage::disk('public')->delete('products/'.basename((string) $product->image));

            $imagePath = basename($this->imageUploadService->store($request->file('image'), 'products'));

            // update product with new image
            $product->update([
                'image' => $imagePath,
                'barcode' => $request->barcode,
                'sku' => $request->sku,
                'title' => $request->title,
                'description' => $request->description,
                'category_id' => $request->category_id,
                'supplier_id' => $this->resolveSupplierId($request),
            'supplier_id' => $this->resolveSupplierId($request),
                'buy_price' => $request->buy_price,
                'sell_price' => $request->sell_price,
                'min_stock' => $request->min_stock ?? 0,
                'max_stock' => $request->max_stock ?? 0,
                'tax_type' => $request->input('tax_type', 'inclusive'),
                'tax_rate' => $request->input('tax_rate', 16.00),
            'sat_clave_prod_serv' => $request->input('sat_clave_prod_serv') ?: '01010101',
            'sat_clave_unidad' => strtoupper($request->input('sat_clave_unidad') ?: 'H87'),
            'sat_objeto_imp' => $request->input('sat_objeto_imp') ?: '02',
                'is_composite' => $request->boolean('is_composite'),
                'track_stock' => $request->boolean('track_stock', true),
            ]);

            if ($request->boolean('is_composite')) {
                $this->syncComponents($product, $request->input('components'));
            } else {
                $this->syncUnits($product, $request->input('units'));
            }

            $this->syncModifiers($request, $product);
        $this->syncPriceListPrices($request, $product);

            $this->logProductUpdate($product, $before);

            return to_route('products.index');
        }

        // update product without image
        $product->update([
            'barcode' => $request->barcode,
            'sku' => $request->sku,
            'title' => $request->title,
            'description' => $request->description,
            'category_id' => $request->category_id,
            'supplier_id' => $this->resolveSupplierId($request),
            'buy_price' => $request->buy_price,
            'sell_price' => $request->sell_price,
            'min_stock' => $request->min_stock ?? 0,
            'max_stock' => $request->max_stock ?? 0,
            'tax_type' => $request->input('tax_type', 'inclusive'),
            'tax_rate' => $request->input('tax_rate', 16.00),
            'sat_clave_prod_serv' => $request->input('sat_clave_prod_serv') ?: '01010101',
            'sat_clave_unidad' => strtoupper($request->input('sat_clave_unidad') ?: 'H87'),
            'sat_objeto_imp' => $request->input('sat_objeto_imp') ?: '02',
            'is_composite' => $request->boolean('is_composite'),
            'track_stock' => $request->boolean('track_stock', true),
        ]);

        if ($request->boolean('is_composite')) {
            $this->syncComponents($product, $request->input('components'));
        } else {
            $this->syncUnits($product, $request->input('units'));
        }

        $this->syncModifiers($request, $product);
        $this->syncPriceListPrices($request, $product);

        $this->logProductUpdate($product, $before);

        // redirect
        return to_route('products.index');
    }

    /** Proveedor elegido o creado rápido por nombre desde el formulario. */
    private function resolveSupplierId(Request $request): ?int
    {
        if ($request->filled('supplier_name')) {
            return Supplier::firstOrCreate(['name' => trim($request->input('supplier_name'))])->id;
        }

        return $request->filled('supplier_id') ? (int) $request->input('supplier_id') : null;
    }

    private function syncPriceListPrices(Request $request, Product $product): void
    {
        if (! $request->has('price_list_prices')) {
            return;
        }
        $activeIds = PriceList::active()->pluck('id')->map(fn ($id) => (string) $id)->all();
        foreach ((array) $request->input('price_list_prices', []) as $listId => $price) {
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

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return Response
     */
    public function destroy($id)
    {
        // find by ID
        $product = Product::findOrFail($id);
        $before = $this->productAuditPayload($product);

        // remove image
        Storage::disk('public')->delete('products/'.basename((string) $product->image));

        // delete
        $product->delete();

        $this->auditLogService->log(
            event: 'product.deleted',
            module: 'products',
            auditable: $product,
            description: 'Producto eliminado.',
            before: $before
        );

        // redirect
        return back();
    }

    private function validateComponentProducts(Request $request, ?Product $product = null): void
    {
        $componentIds = collect($request->input('components'))
            ->pluck('component_product_id')
            ->unique();

        if ($product && $componentIds->contains($product->id)) {
            abort(422, 'Un producto no puede ser componente de sí mismo.');
        }

        $compositeCount = Product::whereIn('id', $componentIds)->where('is_composite', true)->count();

        if ($compositeCount > 0) {
            abort(422, 'Un componente no puede ser otro producto compuesto.');
        }
    }

    private function syncComponents(Product $product, ?array $components): void
    {
        $product->components()->sync(
            collect($components)->mapWithKeys(fn (array $c) => [
                $c['component_product_id'] => ['qty' => (int) $c['qty']],
            ])
        );
    }

    private function syncUnits(Product $product, ?array $units): void
    {
        $rows = collect($units ?? [])
            ->keyBy('unit_id')
            ->map(fn (array $u) => [
                'is_base' => $u['is_base'],
                'conversion_factor' => $u['conversion_factor'],
                'buy_price' => $u['buy_price'] ?? $product->buy_price,
                'sell_price' => $u['sell_price'] ?? $product->sell_price,
                'barcode' => $u['barcode'] ?? null,
            ]);

        if ($rows->isEmpty()) {
            // ponytail: no units sent — only seed default PCS base when product has none (matches docs/features/unit-conversion.md)
            if ($product->units()->exists()) {
                return;
            }

            $pcs = Unit::where('code', 'PCS')->first();
            if ($pcs) {
                $product->units()->attach($pcs->id, [
                    'is_base' => true,
                    'conversion_factor' => 1,
                    'buy_price' => $product->buy_price,
                    'sell_price' => $product->sell_price,
                ]);
            }

            return;
        }

        if (! $rows->contains(fn ($r) => $r['is_base'])) {
            // ponytail: no explicit base unit sent — treat first row as base with factor 1
            $first = $rows->keys()->first();
            $rows[$first] = ['is_base' => true, 'conversion_factor' => 1] + $rows[$first];
        }

        $product->units()->sync($rows->all());
    }

    private function logProductUpdate(Product $product, array $before): void
    {
        $after = $this->productAuditPayload($product->fresh());

        $this->auditLogService->log(
            event: 'product.updated',
            module: 'products',
            auditable: $product,
            description: 'Datos del producto actualizados.',
            before: $before,
            after: $after
        );

        if (
            (int) $before['buy_price'] !== (int) $after['buy_price']
            || (int) $before['sell_price'] !== (int) $after['sell_price']
        ) {
            $this->auditLogService->log(
                event: 'product.price_updated',
                module: 'products',
                auditable: $product,
                description: 'Precio del producto actualizado.',
                before: [
                    'buy_price' => $before['buy_price'],
                    'sell_price' => $before['sell_price'],
                ],
                after: [
                    'buy_price' => $after['buy_price'],
                    'sell_price' => $after['sell_price'],
                ]
            );
        }
    }

    private function syncModifiers(Request $request, Product $product): void
    {
        if ($request->has('modifier_groups')) {
            $this->modifierService->syncProductGroups($product, $request->input('modifier_groups', []));
        }

        if ($request->has('modifier_overrides')) {
            $this->modifierService->syncOverrides($product, $request->input('modifier_overrides', []));
        }
    }

    private function productAuditPayload(Product $product): array
    {
        return $this->auditLogService->only($product->toArray(), [
            'title',
            'barcode',
            'sku',
            'buy_price',
            'sell_price',
            'stock',
            'category_id',
        ]);
    }
}
