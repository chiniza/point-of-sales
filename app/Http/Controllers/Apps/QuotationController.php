<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Setting;
use App\Services\CashierShiftService;
use App\Services\PriceListService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class QuotationController extends Controller
{
    public function __construct(
        private readonly PriceListService $priceListService,
        private readonly CashierShiftService $cashierShiftService,
    ) {}

    public function index(Request $request)
    {
        $quotations = Quotation::query()
            ->with(['customer:id,name,rfc', 'items', 'creator:id,name'])
            ->when($request->search, fn ($q, $s) => $q->where('folio', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$s}%")))
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Dashboard/Quotations/Index', [
            'quotations' => $quotations,
            'customers' => Customer::orderBy('name')->get(['id', 'name', 'rfc', 'price_list_id']),
            'products' => Product::where('is_active', true)->orderBy('title')
                ->get(['id', 'title', 'sku', 'sell_price', 'tax_rate']),
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            'valid_until' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
        ]);

        $customer = ! empty($validated['customer_id']) ? Customer::find($validated['customer_id']) : null;
        $quotation = $this->createQuotation(
            $request->user()->id,
            $customer,
            collect($validated['items'])->map(fn ($i) => [
                'product' => Product::findOrFail($i['product_id']),
                'qty' => (int) $i['qty'],
                'unit_price' => $i['unit_price'] ?? null,
            ])->all(),
            $validated['valid_until'] ?? now()->addDays(15)->toDateString(),
            $validated['note'] ?? null,
            (int) ($validated['discount'] ?? 0),
        );

        return back()->with('success', "Cotización {$quotation->folio} creada.");
    }

    /** Crear cotización desde el carrito actual del POS. */
    public function fromCart(Request $request)
    {
        $validated = $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            'valid_until' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $carts = Cart::with('product')->where('cashier_id', $request->user()->id)->active()->get();
        if ($carts->isEmpty()) {
            return back()->withErrors(['cart' => 'El carrito está vacío, no se puede cotizar.']);
        }
        $customer = ! empty($validated['customer_id']) ? Customer::find($validated['customer_id']) : null;
        $quotation = $this->createQuotation(
            $request->user()->id,
            $customer,
            $carts->map(fn ($c) => ['product' => $c->product, 'qty' => (int) $c->qty, 'unit_price' => null])->all(),
            $validated['valid_until'] ?? now()->addDays(15)->toDateString(),
            $validated['note'] ?? null,
            0,
            $carts->first()->warehouse_id,
        );

        return back()->with('success', "Cotización {$quotation->folio} creada desde el POS.");
    }

    public function updateStatus(Request $request, Quotation $quotation)
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['borrador', 'enviada', 'aceptada', 'vencida'])],
        ]);
        if ($quotation->status === 'convertida') {
            return back()->withErrors(['status' => 'Una cotización convertida ya no cambia de estado.']);
        }
        $quotation->update(['status' => $validated['status']]);

        return back()->with('success', "Cotización {$quotation->folio}: {$validated['status']}.");
    }

    /** Convertir a venta: carga los productos al carrito del POS con el cliente de la cotización. */
    public function convert(Request $request, Quotation $quotation)
    {
        if ($quotation->status === 'convertida') {
            return back()->withErrors(['status' => 'Esta cotización ya fue convertida a venta.']);
        }
        $shift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);
        if (! $shift) {
            return back()->withErrors(['status' => 'Abre tu turno de caja en el POS para convertir la cotización a venta.']);
        }
        DB::transaction(function () use ($request, $quotation, $shift) {
            Cart::where('cashier_id', $request->user()->id)->active()->delete();
            foreach ($quotation->items as $item) {
                if (! $item->product_id) {
                    continue;
                }
                $product = Product::find($item->product_id);
                Cart::create([
                    'cashier_id' => $request->user()->id,
                    'warehouse_id' => $shift->warehouse_id,
                    'product_id' => $item->product_id,
                    'unit_id' => $product?->baseUnit()?->id,
                    'conversion_factor' => 1,
                    'qty' => $item->qty,
                    'price' => $item->unit_price * $item->qty,
                ]);
            }
            $quotation->update(['status' => 'convertida']);
        });

        return redirect()->route('transactions.index', array_filter([
            'customer_id' => $quotation->customer_id,
        ]))->with('success', "Cotización {$quotation->folio} cargada en el POS para cobrar.");
    }

    public function pdf(Quotation $quotation)
    {
        $quotation->load(['customer', 'items', 'creator']);
        $pdf = Pdf::loadView('quotations.pdf', [
            'quotation' => $quotation,
            'storeName' => Setting::getForOutlet('store_name', null, 'Tienda Médica Health Care'),
            'storeAddress' => Setting::getForOutlet('store_address', null, ''),
            'storePhone' => Setting::getForOutlet('store_phone', null, ''),
        ]);

        return $pdf->download("cotizacion-{$quotation->folio}.pdf");
    }

    private function createQuotation(int $userId, ?Customer $customer, array $lines, ?string $validUntil, ?string $note, int $discount, ?int $warehouseId = null): Quotation
    {
        return DB::transaction(function () use ($userId, $customer, $lines, $validUntil, $note, $discount, $warehouseId) {
            $priceList = $this->priceListService->getApplicablePriceList($customer);
            $subtotal = 0;
            $taxTotal = 0;
            $items = [];
            foreach ($lines as $line) {
                $product = $line['product'];
                // Precio de la lista del cliente; editable si viene unit_price.
                $unitPrice = $line['unit_price'] !== null
                    ? (int) $line['unit_price']
                    : $this->priceListService->getBasePrice($product, $customer);
                $lineTotal = $unitPrice * $line['qty'];
                $taxRate = (float) ($product->tax_rate ?? 16);
                // Precios con IVA incluido: el IVA se desglosa, no se suma.
                $tax = $taxRate > 0 ? (int) round($lineTotal - $lineTotal / (1 + $taxRate / 100)) : 0;
                $subtotal += $lineTotal - $tax;
                $taxTotal += $tax;
                $items[] = [
                    'product_id' => $product->id,
                    'description' => $product->title,
                    'qty' => $line['qty'],
                    'unit_price' => $unitPrice,
                    'tax_rate' => $taxRate,
                    'line_total' => $lineTotal,
                ];
            }
            $total = max(0, $subtotal + $taxTotal - $discount);
            $quotation = Quotation::create([
                'folio' => 'COT-'.now()->format('Ymd').'-'.str_pad((string) (Quotation::count() + 1), 4, '0', STR_PAD_LEFT),
                'customer_id' => $customer?->id,
                'warehouse_id' => $warehouseId,
                'price_list_id' => $priceList?->id,
                'created_by' => $userId,
                'status' => 'borrador',
                'valid_until' => $validUntil,
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'discount' => $discount,
                'total' => $total,
                'note' => $note,
            ]);
            $quotation->items()->createMany($items);

            return $quotation;
        });
    }
}
