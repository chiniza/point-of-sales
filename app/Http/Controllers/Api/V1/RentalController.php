<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponder;
use App\Models\Rental;
use App\Models\RentalUnit;
use App\Services\NetworkPrintService;
use App\Services\RentalService;
use App\Services\RentalTicketService;
use App\Services\TicketFormatService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Rentas de equipo por API: unidades por serie, rentas, devolución, contrato. */
class RentalController extends Controller
{
    use ApiResponder;

    public function __construct(private readonly RentalService $rentals) {}

    public function units(Request $request): JsonResponse
    {
        $units = RentalUnit::with(['product:id,title', 'warehouse:id,name,code'])
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->integer('warehouse_id'), fn ($q, $id) => $q->where('warehouse_id', $id))
            ->latest()->paginate($this->perPage());

        return $this->paginated($units);
    }

    public function storeUnit(Request $request): JsonResponse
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

        return $this->created(RentalUnit::create($data + ['status' => $data['status'] ?? 'disponible'])->load(['product:id,title', 'warehouse:id,name']));
    }

    public function updateUnit(Request $request, RentalUnit $unit): JsonResponse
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
        return $this->ok($this->rentals->updateUnit($unit, $data));
    }

    public function index(Request $request): JsonResponse
    {
        $rentals = Rental::with(['unit.product:id,title', 'customer:id,name,no_telp', 'warehouseOut:id,name', 'warehouseReturn:id,name', 'receivable:id,invoice,total,paid,status,due_date'])
            ->when($request->string('status')->toString(), function ($q, $s) {
                $s === 'vencida'
                    ? $q->where('status', 'activa')->where('due_at', '<', now())
                    : $q->where('status', $s);
            })
            ->when($request->integer('customer_id'), fn ($q, $id) => $q->where('customer_id', $id))
            ->latest()->paginate($this->perPage());

        return $this->paginated($rentals);
    }

    public function store(Request $request): JsonResponse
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
            'payment_method' => 'nullable|in:cash,card,bank_transfer,mercado_pago,pay_later','bank_account_id'=>'nullable|integer|exists:bank_accounts,id',
        ]);

        return $this->created($this->rentals->create(
            $data,
            $request->user()?->id,
            // Override solo con la ability rentals-override en el token.
            (bool) $request->user()?->tokenCan('rentals-override'),
        ));
    }

    public function show(Rental $rental): JsonResponse
    {
        return $this->ok($rental->load(['unit.product:id,title', 'customer', 'warehouseOut:id,name', 'warehouseReturn:id,name', 'receivable']));
    }

    public function returnRental(Request $request, Rental $rental): JsonResponse
    {
        $data = $request->validate([
            'warehouse_return_id' => 'nullable|exists:warehouses,id',
            'returned_at' => 'nullable|date',
            'damage_charge' => 'nullable|numeric|min:0',
            'return_condition' => 'nullable|string',
            'to_maintenance' => 'nullable|boolean',
            'payment_method' => 'nullable|in:cash,card,bank_transfer,mercado_pago,pay_later','bank_account_id'=>'nullable|integer|exists:bank_accounts,id',
        ]);

        return $this->ok($this->rentals->returnRental($rental, $data, $request->user()?->id));
    }

    public function cancel(Rental $rental): JsonResponse
    {
        return $this->ok($this->rentals->cancel($rental));
    }

    public function summary(): JsonResponse
    {
        return $this->ok($this->rentals->summary());
    }

    public function contract(Rental $rental)
    {
        $rental->load(['unit.product', 'customer', 'warehouseOut', 'warehouseReturn', 'creator']);

        return Pdf::loadView('rentals.contract', ['rental' => $rental])
            ->download('contrato-renta-'.$rental->folio.'.pdf');
    }

    /** Ticket de renta: datos + texto térmico listo para imprimir. */
    public function ticket(Request $request, Rental $rental, RentalTicketService $tickets): JsonResponse
    {
        $paperSize = $request->string('paper_size')->toString() === '58mm' ? '58mm' : '80mm';

        return $this->ok([
            ...$tickets->data($rental),
            'paper_size' => $paperSize,
            'text' => $tickets->text($rental, $paperSize),
        ]);
    }

    /** Imprime el ticket en la térmica de red de la sucursal de salida. */
    public function ticketNetwork(Rental $rental, RentalTicketService $tickets, NetworkPrintService $network): JsonResponse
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
            return $this->error($e->getMessage(), 502);
        }

        return $this->ok(['printed' => true, 'mode' => 'network']);
    }
}
