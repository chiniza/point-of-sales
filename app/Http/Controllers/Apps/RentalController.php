<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Rental;
use App\Models\RentalUnit;
use App\Models\Warehouse;
use App\Services\RentalService;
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
            'rentals' => Rental::with(['unit.product:id,title', 'customer:id,name,no_telp', 'warehouseOut:id,name', 'warehouseReturn:id,name'])->latest()->limit(100)->get(),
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
        if ($unit->status === 'rentado' && ($data['status'] ?? 'rentado') !== 'rentado') {
            return back()->withErrors(['status' => 'La unidad está rentada; registra la devolución primero.']);
        }
        $unit->update($data);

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
        ]);
        $rental = $this->rentals->create($data, $request->user()->id);

        return back()->with('success', 'Renta '.$rental->folio.' creada. Cobrar renta + depósito: $'.number_format($rental->total_to_collect, 2));
    }

    public function returnRental(Request $request, Rental $rental)
    {
        $data = $request->validate([
            'warehouse_return_id' => 'nullable|exists:warehouses,id',
            'returned_at' => 'nullable|date',
            'damage_charge' => 'nullable|numeric|min:0',
            'return_condition' => 'nullable|string',
            'to_maintenance' => 'nullable|boolean',
        ]);
        $rental = $this->rentals->returnRental($rental, $data);

        return back()->with('success', 'Devolución registrada. Depósito a regresar: $'.number_format((float) $rental->deposit_returned, 2));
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
}
