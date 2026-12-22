<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponder;
use App\Models\Brand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    use ApiResponder;

    /** GET /api/v1/brands */
    public function index(Request $request): JsonResponse
    {
        $brands = Brand::query()
            ->when($request->string('search')->toString(), fn ($q, $search) => $q->where('name', 'like', "%{$search}%"))
            ->withCount('products')
            ->orderBy('name')
            ->paginate($this->perPage());

        return $this->paginated($brands, $brands->getCollection()->map(fn (Brand $brand) => [
            'id' => $brand->id,
            'name' => $brand->name,
            'products_count' => $brand->products_count,
        ]));
    }

    /** POST /api/v1/brands */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $brand = Brand::firstOrCreate(['name' => trim($validated['name'])]);

        return $this->created(['id' => $brand->id, 'name' => $brand->name], 'Marca se creó correctamente');
    }

    /** PUT/PATCH /api/v1/brands/{brand} */
    public function update(Request $request, Brand $brand): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:255', 'unique:brands,name,'.$brand->id]]);
        $brand->update(['name' => trim($validated['name'])]);

        return $this->ok(['id' => $brand->id, 'name' => $brand->name], 'Marca se actualizó correctamente');
    }

    /** DELETE /api/v1/brands/{brand} */
    public function destroy(Brand $brand): JsonResponse
    {
        $brand->delete(); // products.brand_id queda null (nullOnDelete)

        return $this->noContent();
    }
}
