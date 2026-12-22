<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Api\StoreCustomerRequest;
use App\Http\Requests\Customer\Api\UpdateCustomerRequest;
use App\Http\Resources\CustomerResource;
use App\Http\Traits\ApiResponder;
use App\Models\Customer;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    use ApiResponder;

    public function __construct(
        private readonly LoyaltyService $loyaltyService
    ) {}

    /**
     * GET /api/v1/customers?search=&loyalty=&page=&per_page=
     */
    public function index(Request $request): JsonResponse
    {
        $customers = Customer::query()
            ->with('priceList:id,name,slug')
            ->when($request->string('search')->toString(), function ($q, $search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('no_telp', 'like', "%{$search}%")
                        ->orWhere('member_code', 'like', "%{$search}%")
                        ->orWhere('rfc', 'like', "%{$search}%");
                });
            })
            ->when($request->integer('price_list_id'), fn ($q, $id) => $q->where('price_list_id', $id))
            ->when($request->string('loyalty')->toString() === 'member', fn ($q) => $q->where('is_loyalty_member', true))
            ->orderByDesc('created_at')
            ->paginate($this->perPage());

        return $this->paginated($customers, CustomerResource::collection($customers));
    }

    /**
     * POST /api/v1/customers
     */
    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $customer = Customer::create([
            'name' => $validated['name'],
            'no_telp' => $validated['no_telp'],
            'address' => $validated['address'] ?? '',
            'is_loyalty_member' => $validated['is_loyalty_member'] ?? false,
            'loyalty_tier' => $validated['loyalty_tier'] ?? 'regular',
            'province_name' => $validated['province_name'] ?? null,
            'regency_name' => $validated['regency_name'] ?? null,
            'district_name' => $validated['district_name'] ?? null,
            'village_name' => $validated['village_name'] ?? null,
            'price_list_id' => $validated['price_list_id'] ?? null,
            'credit_limit' => $validated['credit_limit'] ?? null,
            'rfc' => isset($validated['rfc']) ? strtoupper($validated['rfc']) : null,
            'razon_social' => $validated['razon_social'] ?? null,
            'regimen_fiscal' => $validated['regimen_fiscal'] ?? null,
            'uso_cfdi' => $validated['uso_cfdi'] ?? null,
            'codigo_postal_fiscal' => $validated['codigo_postal_fiscal'] ?? null,
            'email_facturacion' => $validated['email_facturacion'] ?? null,
        ]);

        if ($customer->is_loyalty_member) {
            $this->loyaltyService->ensureMembership($customer);
        }

        return $this->created(new CustomerResource($customer->load('priceList:id,name,slug')), 'Cliente se creó correctamente');
    }

    /**
     * GET /api/v1/customers/{customer}
     */
    public function show(Request $request, Customer $customer): JsonResponse
    {
        return $this->ok(new CustomerResource($customer->load('priceList:id,name,slug')));
    }

    /**
     * PUT/PATCH /api/v1/customers/{customer}
     */
    public function update(UpdateCustomerRequest $request, Customer $customer): JsonResponse
    {
        $validated = $request->validated();
        if (! empty($validated['rfc'])) {
            $validated['rfc'] = strtoupper($validated['rfc']);
        }

        $customer->update($validated);

        if (! empty($validated['is_loyalty_member'])) {
            $this->loyaltyService->ensureMembership($customer);
        }

        return $this->ok(new CustomerResource($customer->fresh()->load('priceList:id,name,slug')), 'Cliente se actualizó correctamente');
    }

    /**
     * DELETE /api/v1/customers/{customer}
     */
    public function destroy(Request $request, Customer $customer): JsonResponse
    {
        $customer->delete();

        return $this->noContent();
    }
}
