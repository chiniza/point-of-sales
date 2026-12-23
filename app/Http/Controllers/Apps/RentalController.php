<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Rental;
use App\Models\RentalUnit;
use App\Models\Warehouse;
use App\Services\NetworkPrintService;
use App\Services\RentalService;
use App\Services\RentalTicketService;
use App\Services\TicketFormatService;
use App\Support\Appearance\Appearance;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Inertia\Inertia;

class RentalController extends Controller
{
    public function __construct(private readonly RentalService $rentals) {}

    public function index(Request $request)
    {
        return Inertia::render(Appearance::page($request->user(), 'Dashboard/Rentals/Index'), [
            'units' => RentalUnit::with(['product:id,title', 'warehouse:id,name,code'])->latest()->get(),
            'rentals' => Rental::with(['unit.product:id,title', 'customer:id,name,no_telp', 'warehouseOut:id,name', 'warehouseReturn:id,name', 'receivable:id,invoice,total,paid,status,due_date'])->latest()->limit(100)->get(),
            'summary' => $this->rentals->summary(),
            'products' => Product::orderBy('title')->get(['id', 'title']),
            'customers' => Customer::orderBy('name')->get(['id', 'name', 'no_telp', 'rfc']),
            'warehouses' => Warehouse::active()->orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }

    public function storeUnit(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'required|exists:products,id',
            'warehouse_id' => 'required|exists:warehouses,id',
            'serial_number' => 'required|string|max:100|unique:rental_units,serial_number',
            'status' => 'nullable|in:disponible,mantenimiento,baja',
            'daily_rate' => 'nullable|numeric|min:0',
            'weekly_rate' => 'nullable|numeric|min:0',
            'monthly_rate' => 'nullable|numeric|min:0',
            'deposit_amount' => 'nullable|numeric|min:0',
            'late_fee_per_day' => 'nullable|numeric|min:0',
            'condition_notes' => 'nullable|string',
        ]);
        RentalUnit::create($data + ['status' => $data['status'] ?? 'disponible']);

        return back()->with('success', 'Unidad de renta registrada.');
    }

    public function updateUnit(Request $request, RentalUnit $unit)
    {
        $data = $request->validate([
            'warehouse_id' => 'sometimes|exists:warehouses,id',
            'status' => 'sometimes|in:disponible,rentado,mantenimiento,baja',
            'daily_rate' => 'sometimes|numeric|min:0',
            'weekly_rate' => 'sometimes|numeric|min:0',
            'monthly_rate' => 'sometimes|numeric|min:0',
            'deposit_amount' => 'sometimes|numeric|min:0',
            'late_fee_per_day' => 'sometimes|numeric|min:0',
            'condition_notes' => 'nullable|string',
        ]);
        // Guarda en el servicio: rentada no se libera ni cambia de sucursal.
        $this->rentals->updateUnit($unit, $data);

        return back()->with('success', 'Unidad actualizada.');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'rental_unit_id' => 'required|exists:rental_units,id',
            'customer_id' => 'required|exists:customers,id',
            'starts_at' => 'nullable|date',
            'due_at' => 'required|date',
            'rate_type' => 'required|in:dia,semana,mes',
            'rate_amount' => 'nullable|numeric|min:0',
            'periods' => 'nullable|integer|min:1',
            'deposit_amount' => 'nullable|numeric|min:0',
            'late_fee_per_day' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'payment_method' => 'nullable|in:'.implode(',', RentalService::PAYMENT_METHODS),'bank_account_id'=>'nullable|integer|exists:bank_accounts,id',
        ]);
        $rental = $this->rentals->create($data, $request->user()->id, $request->user()->can('rentals-override'));

        $message = 'Renta '.$rental->folio.' creada. ';
        $message .= match (true) {
            (bool) $rental->payment_pending => 'Cobro de $'.number_format($rental->total_to_collect, 2).' registrado, pendiente de aprobación.',
            filled($rental->payment_method) => 'Cobrado renta + depósito: $'.number_format($rental->total_to_collect, 2).' ('.$rental->payment_method.').',
            default => 'Cobrar renta + depósito: $'.number_format($rental->total_to_collect, 2).' (cuenta por cobrar '.$rental->folio.').',
        };

        return back()->with('success', $message);
    }

    public function returnRental(Request $request, Rental $rental)
    {
        $data = $request->validate([
            'warehouse_return_id' => 'nullable|exists:warehouses,id',
            'returned_at' => 'nullable|date',
            'damage_charge' => 'nullable|numeric|min:0',
            'return_condition' => 'nullable|string',
            'to_maintenance' => 'nullable|boolean',
            'payment_method' => 'nullable|in:'.implode(',', RentalService::PAYMENT_METHODS),'bank_account_id'=>'nullable|integer|exists:bank_accounts,id',
        ]);
        $rental = $this->rentals->returnRental($rental, $data, $request->user()->id);

        $message = 'Devolución registrada. ';
        $message .= match (true) {
            $rental->settlement_amount !== null && $rental->settlement_amount < 0 => 'Depósito regresado: $'.number_format(abs($rental->settlement_amount), 2).' ('.$rental->payment_method.').',
            $rental->settlement_amount !== null && $rental->settlement_amount > 0 => 'Cobrado al devolver: $'.number_format($rental->settlement_amount, 2).' ('.$rental->payment_method.').',
            default => 'Depósito a regresar: $'.number_format((float) $rental->deposit_returned, 2).' (saldo en cuenta por cobrar '.$rental->folio.').',
        };

        return back()->with('success', $message);
    }

    public function cancel(Rental $rental)
    {
        $this->rentals->cancel($rental);

        return back()->with('success', 'Renta cancelada, unidad disponible.');
    }

    public function contract(Rental $rental)
    {
        $rental->load(['unit.product', 'customer', 'warehouseOut', 'warehouseReturn', 'creator']);

        return Pdf::loadView('rentals.contract', ['rental' => $rental])
            ->download('contrato-renta-'.$rental->folio.'.pdf');
    }

    /** Ticket térmico/web de la renta (crear, devolver y reimprimir). */
    public function ticket(Request $request, Rental $rental, RentalTicketService $tickets)
    {
        return view('rentals.ticket', [
            'ticket' => $tickets->data($rental),
            'ticketText' => $tickets->text($rental),
            'autoPrint' => $request->boolean('print'),
            'networkUrl' => route('rentals.ticket.network', $rental),
        ]);
    }

    /** Mismo ticket directo a la impresora térmica de red de la sucursal. */
    public function ticketNetwork(Rental $rental, RentalTicketService $tickets, NetworkPrintService $network)
    {
        $rental->loadMissing('warehouseOut.outlet');
        $outlet = $rental->warehouseOut?->outlet;
        $format = app(TicketFormatService::class)->forOutlet($outlet);

        try {
            $network->send($tickets->text($rental), $outlet, 5, [
                'auto_cut' => $format['auto_cut'],
                'open_drawer' => $format['open_drawer'] === 'always',
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['printed' => false, 'message' => $e->getMessage()], 502);
        }

        return response()->json(['printed' => true, 'mode' => 'network']);
    }
}
