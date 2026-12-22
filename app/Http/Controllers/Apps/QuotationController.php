<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Setting;
use App\Services\DocumentTicketService;
use App\Services\NetworkPrintService;
use App\Services\OutletAccessService;
use App\Services\QuotationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class QuotationController extends Controller
{
    public function __construct(
        private readonly QuotationService $quotationService,
        private readonly OutletAccessService $outletAccess,
    ) {}

    public function index(Request $request)
    {
        $warehouseIds = $this->outletAccess->warehousesFor($request->user())->pluck('id');

        $base = Quotation::query()
            // Solo sucursales del usuario (las viejas sin almacén se ven).
            ->where(fn ($q) => $q->whereIn('warehouse_id', $warehouseIds)
                ->orWhereNull('warehouse_id'));

        $summary = [];
        foreach (Quotation::STATUSES as $status) {
            $summary[$status] = (clone $base)->effectiveStatus($status)->count();
        }

        $quotations = (clone $base)
            ->with([
                'customer:id,name,rfc,no_telp,price_list_id',
                'items',
                'creator:id,name',
                'warehouse:id,name,outlet_id',
                'warehouse.outlet:id,name',
                'priceList:id,name',
                'convertedTransaction:id,invoice',
            ])
            ->when($request->search, fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('folio', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$s}%")
                    ->orWhere('rfc', 'like', "%{$s}%"))))
            ->effectiveStatus($request->status)
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Dashboard/Quotations/Index', [
            'quotations' => $quotations,
            'summary' => $summary,
            'customers' => Customer::with('priceList:id,name')->orderBy('name')
                ->get(['id', 'name', 'rfc', 'no_telp', 'price_list_id']),
            // Precio por lista para que el formulario cotice con la lista
            // del cliente, no siempre a precio de menudeo.
            'products' => Product::where('is_active', true)->orderBy('title')
                ->with('priceListItems:product_id,price_list_id,price')
                ->get(['id', 'title', 'sku', 'sell_price', 'tax_rate'])
                ->map(fn (Product $p) => [
                    'id' => $p->id,
                    'title' => $p->title,
                    'sku' => $p->sku,
                    'sell_price' => (int) $p->sell_price,
                    'tax_rate' => (float) $p->tax_rate,
                    'prices' => $p->priceListItems
                        ->mapWithKeys(fn ($i) => [$i->price_list_id => (int) $i->price]),
                ]),
            'defaultValidUntil' => now()->addDays(15)->toDateString(),
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validateQuotation($request, creating: true);
        $quotation = $this->quotationService->create(
            $request->user()->id,
            $this->customer($validated),
            $this->lines($validated['items']),
            $validated['valid_until'] ?? now()->addDays(15)->toDateString(),
            $validated['note'] ?? null,
            (int) ($validated['discount'] ?? 0),
            // Sucursal que cotiza: su WhatsApp enviará la cotización.
            $this->outletAccess->activeOutlet($request)?->warehouses()
                ->where('is_active', true)->orderBy('sort_order')->orderBy('id')->value('id'),
        );

        return back()->with('success', "Cotización {$quotation->folio} creada.");
    }

    public function update(Request $request, Quotation $quotation)
    {
        $this->authorizeQuotation($request, $quotation);
        $validated = $this->validateQuotation($request, creating: false);
        $this->quotationService->update(
            $quotation,
            $this->customer($validated),
            $this->lines($validated['items']),
            $validated['valid_until'] ?? $quotation->valid_until?->toDateString(),
            $validated['note'] ?? null,
            (int) ($validated['discount'] ?? 0),
        );

        return back()->with('success', "Cotización {$quotation->folio} actualizada.");
    }

    public function destroy(Request $request, Quotation $quotation)
    {
        $this->authorizeQuotation($request, $quotation);
        $this->quotationService->delete($quotation);

        return back()->with('success', "Cotización {$quotation->folio} eliminada.");
    }

    /** Crear cotización desde el carrito actual del POS. */
    public function fromCart(Request $request)
    {
        $validated = $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable', 'integer', 'min:0'],
        ]);
        $quotation = $this->quotationService->createFromCart(
            $request->user(),
            $this->customer($validated),
            $validated['valid_until'] ?? now()->addDays(15)->toDateString(),
            $validated['note'] ?? null,
            (int) ($validated['discount'] ?? 0),
        );

        return back()->with('success', "Cotización {$quotation->folio} creada desde el POS por $".number_format((int) $quotation->total, 2).'.');
    }

    public function updateStatus(Request $request, Quotation $quotation)
    {
        $this->authorizeQuotation($request, $quotation);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['borrador', 'enviada', 'aceptada'])],
        ]);
        $this->quotationService->updateStatus($quotation, $validated['status']);

        return back()->with('success', "Cotización {$quotation->folio}: {$validated['status']}.");
    }

    /** Convertir a venta: carga los productos al carrito del POS con el cliente y descuento de la cotización. */
    public function convert(Request $request, Quotation $quotation)
    {
        $this->authorizeQuotation($request, $quotation);
        $this->quotationService->convertToCart($request->user(), $quotation);

        return redirect()->route('transactions.index', array_filter([
            'customer_id' => $quotation->customer_id,
            'discount' => $quotation->discount > 0 ? $quotation->discount : null,
            'quotation' => $quotation->folio,
        ]))->with('success', "Cotización {$quotation->folio} cargada en el POS para cobrar.");
    }

    public function pdf(Request $request, Quotation $quotation)
    {
        $this->authorizeQuotation($request, $quotation);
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

    /** Ticket térmico de la cotización (formato de la sucursal/caja). */
    public function ticket(Request $request, Quotation $quotation, DocumentTicketService $tickets)
    {
        $this->authorizeQuotation($request, $quotation);

        return view('tickets.document', [
            'ticket' => $tickets->quotation($quotation, $request->query('caja')),
            'autoPrint' => $request->boolean('print'),
            'networkUrl' => route('quotations.ticket.network', $quotation),
        ]);
    }

    public function ticketNetwork(Request $request, Quotation $quotation, DocumentTicketService $tickets, NetworkPrintService $network)
    {
        $this->authorizeQuotation($request, $quotation);
        $ticket = $tickets->quotation($quotation, $request->input('caja'));

        try {
            $network->send($ticket['text'], $ticket['outlet'], 5, [
                'auto_cut' => $ticket['format']['auto_cut'],
                'open_drawer' => $ticket['format']['open_drawer'] === 'always',
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['printed' => false, 'message' => $e->getMessage()], 502);
        }

        return response()->json(['printed' => true, 'mode' => 'network']);
    }

    /** La cotización es de una sucursal del usuario (o vieja, sin almacén). */
    private function authorizeQuotation(Request $request, Quotation $quotation): void
    {
        if ($quotation->warehouse_id === null) {
            return;
        }
        abort_unless(
            $this->outletAccess->canUseWarehouse($request->user(), $quotation->warehouse),
            404,
        );
    }

    private function validateQuotation(Request $request, bool $creating): array
    {
        return $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            // Al crear, la vigencia no puede nacer vencida. Al editar sí
            // se acepta cualquier fecha (extender/reactivar es el caso).
            'valid_until' => ['nullable', 'date', ...($creating ? ['after_or_equal:today'] : [])],
            'note' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:100000'],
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
}
