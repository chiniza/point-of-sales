<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\CashRegister\CashRegisterRequest;
use App\Models\CashRegister;
use App\Models\Warehouse;
use App\Services\CashRegisterService;
use App\Support\Appearance\Appearance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configuración → Cajas: varias cajas por sucursal, cada una con papel
 * 58/80, impresora y serie de venta propia.
 */
class CashRegisterController extends Controller
{ use \App\Http\Controllers\Concerns\ScopesWarehouses;
    public function __construct(private readonly CashRegisterService $registers) {}

    public function index(Request $request): Response
    {
        $ids=$this->scopedWarehouseIds($request); $warehouses = Warehouse::active()->whereIn('id',$ids)
            ->with('outlet:id,code,name,is_sales_enabled')
            ->orderBy('sort_order')->orderBy('code')
            ->get()
            ->filter(fn (Warehouse $warehouse) => $warehouse->type !== 'warehouse'
                && (! $warehouse->outlet || $warehouse->outlet->is_sales_enabled))
            // Una opción por sucursal: su almacén de venta, no cada almacén.
            ->unique(fn (Warehouse $warehouse) => $warehouse->outlet_id ?? 'wh-'.$warehouse->id)
            ->map(fn (Warehouse $warehouse) => [
                'id' => $warehouse->id,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'outlet_id' => $warehouse->outlet_id,
                'outlet_name' => $warehouse->outlet?->name,
            ])
            ->values();

        return Inertia::render(Appearance::page($request->user(), 'Dashboard/Settings/CashRegisters'), [
            'registers' => $this->registers->list()->whereIn('warehouse_id',$ids)
                ->map(fn (CashRegister $register) => $this->registers->payload($register))
                ->all(),
            'warehouses' => $warehouses,
        ]);
    }

    public function store(CashRegisterRequest $request): RedirectResponse
    { $this->assertWarehouseScope($request,$request->validated('warehouse_id') ?? Warehouse::where('outlet_id',$request->validated('outlet_id'))->value('id'));
        $register = $this->registers->create($request->validated());

        return back()->with('success', "Caja {$register->name} creada en {$register->warehouse?->name}.");
    }

    public function update(CashRegisterRequest $request, CashRegister $cashRegister): RedirectResponse
    { $this->assertWarehouseScope($request,$cashRegister->warehouse_id); if($request->validated('warehouse_id')) $this->assertWarehouseScope($request,$request->validated('warehouse_id'));
        $register = $this->registers->update($cashRegister, $request->validated());

        return back()->with('success', "Caja {$register->name} actualizada.");
    }

    public function toggle(Request $request,CashRegister $cashRegister): RedirectResponse
    { $this->assertWarehouseScope($request,$cashRegister->warehouse_id);
        $register = $this->registers->update($cashRegister, [
            'is_active' => ! $cashRegister->is_active,
        ]);

        return back()->with('success', $register->is_active
            ? "Caja {$register->name} activada."
            : "Caja {$register->name} desactivada.");
    }

    public function destroy(Request $request,CashRegister $cashRegister): RedirectResponse
    { $this->assertWarehouseScope($request,$cashRegister->warehouse_id);
        $this->registers->delete($cashRegister);

        return back()->with('success', 'Caja eliminada.');
    }
}
