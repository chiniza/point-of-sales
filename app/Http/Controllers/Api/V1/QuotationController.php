<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\QuotationResource;
use App\Http\Traits\ApiResponder;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Setting;
use App\Services\QuotationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Cotizaciones por API: CRUD + estado + convertir al carrito del POS.
 * Misma lógica que el dashboard vía QuotationService.
 */
class QuotationController extends Controller
{
    use ApiResponder;

    public function __construct(private readonly QuotationService $quotations) {}

    /** GET /api/v1/quotations?search=&status=&customer_id=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $quotations = Quotation::query()
            ->with(['customer:id,name,rfc', 'items', 'creator:id,name'])
            ->when($request->string('search')->toString(), fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('folio', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$s}%"))))
            ->effectiveStatus($request->string('status')->toString() ?: null)
            ->when($request->integer('customer_id'), fn ($q, $id) => $q->where('customer_id', $id))
            ->latest()
            ->paginate($this->perPage());

        return $this->paginated($quotations, QuotationResource::collection($quotations));
    }

    /** POST /api/v1/quotations */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateQuotation($request);
        $quotation = $this->quotations->create(
            $request->user()->id,
            $this->customer($validated),
            $this->lines($validated['items']),
            $validated['valid_until'] ?? now()->addDays(15)->toDateString(),
            $validated['note'] ?? null,
            (int) ($validated['discount'] ?? 0),
            $validated['warehouse_id'] ?? null,
        );

        return $this->created(new QuotationResource($this->load($quotation)), 'Cotización creada correctamente');
    }

    /** POST /api/v1/quotations/from-cart — desde el carrito actual del POS. */
    public function fromCart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable', 'integer', 'min:0'],
        ]);
        try {
            $quotation = $this->quotations->createFromCart(
                $request->user(),
                $this->customer($validated),
                $validated['valid_until'] ?? now()->addDays(15)->toDateString(),
                $validated['note'] ?? null,
                (int) ($validated['discount'] ?? 0),
            );
        } catch (ValidationException $e) {
            return $this->error($e->validator->errors()->first(), 422);
        }

        return $this->created(new QuotationResource($this->load($quotation)), 'Cotización creada desde el POS');
    }

    /** GET /api/v1/quotations/{quotation} */
    public function show(Quotation $quotation): JsonResponse
    {
        return $this->ok(new QuotationResource($this->load($quotation)));
    }

    /** PUT/PATCH /api/v1/quotations/{quotation} — reemplaza partidas y recalcula. */
    public function update(Request $request, Quotation $quotation): JsonResponse
    {
        $validated = $this->validateQuotation($request);
        $quotation = $this->quotations->update(
            $quotation,
            $this->customer($validated),
            $this->lines($validated['items']),
            $validated['valid_until'] ?? $quotation->valid_until?->toDateString(),
            $validated['note'] ?? null,
            (int) ($validated['discount'] ?? 0),
        );

        return $this->ok(new QuotationResource($this->load($quotation)), 'Cotización actualizada correctamente');
    }

    /** DELETE /api/v1/quotations/{quotation} */
    public function destroy(Quotation $quotation): JsonResponse
    {
        $this->quotations->delete($quotation);

        return $this->noContent();
    }

    /** PATCH /api/v1/quotations/{quotation}/status */
    public function updateStatus(Request $request, Quotation $quotation): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['borrador', 'enviada', 'aceptada'])],
        ]);
        $quotation = $this->quotations->updateStatus($quotation, $validated['status']);

        return $this->ok(new QuotationResource($this->load($quotation)), 'Estado de la cotización actualizado');
    }

    /**
     * POST /api/v1/quotations/{quotation}/convert
     * Carga las partidas al carrito del POS del usuario (requiere turno abierto);
     * el cobro se hace con POST /api/v1/pos/checkout.
     */
    public function convert(Request $request, Quotation $quotation): JsonResponse
    {
        $quotation = $this->quotations->convertToCart($request->user(), $quotation);

        return $this->ok([
            'quotation' => new QuotationResource($this->load($quotation)),
            'customer_id' => $quotation->customer_id,
            'discount' => (int) $quotation->discount,
            'cart_items' => Cart::where('cashier_id', $request->user()->id)->active()->count(),
        ], 'Cotización cargada en el POS para cobrar');
    }

    /** GET /api/v1/quotations/{quotation}/pdf */
    public function pdf(Quotation $quotation)
    {
        $quotation->load(['customer', 'items', 'creator', 'warehouse.outlet', 'priceList']);
        $outlet = $quotation->warehouse?->outlet;
        $pdf = Pdf::loadView('quotations.pdf', [
            'quotation' => $quotation,
            'storeName' => Setting::getForOutlet('store_name', $outlet, 'Tienda Médica Health Care'),
            'storeAddress' => Setting::getForOutlet('store_address', $outlet, ''),
            'storePhone' => Setting::getForOutlet('store_phone', $outlet, ''),
            'branchName' => $outlet?->name,
        ]);

        return $pdf->download("cotizacion-{$quotation->folio}.pdf");
    }

    private function validateQuotation(Request $request): array
    {
        return $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            'warehouse_id' => ['nullable', 'exists:warehouses,id'],
            'valid_until' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
        ]);
    }

    private function customer(array $validated): ?Customer
    {
        return ! empty($validated['customer_id']) ? Customer::find($validated['customer_id']) : null;
    }

    private function lines(array $items): array
    {
        return collect($items)->map(fn ($i) => [
            'product' => Product::findOrFail($i['product_id']),
            'qty' => (int) $i['qty'],
            'unit_price' => $i['unit_price'] ?? null,
        ])->all();
    }

    private function load(Quotation $quotation): Quotation
    {
        return $quotation->load(['customer:id,name,rfc', 'items', 'creator:id,name']);
    }
}
