<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CashRegister\CashRegisterRequest;
use App\Http\Traits\ApiResponder;
use App\Models\CashRegister;
use App\Services\CashRegisterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Cajas por sucursal por API (abilities de settings de tienda).
 * Filtros de lista: warehouse_id, outlet_id, is_active.
 * El alta acepta series_prefix / series_next_number para la serie de
 * venta propia de la caja en el mismo payload.
 */
class CashRegisterController extends Controller
{
    use ApiResponder; use \App\Http\Controllers\Concerns\ScopesWarehouses;

    public function __construct(private readonly CashRegisterService $registers) {}

    public function index(Request $request): JsonResponse
    {
        $onlyActive = $request->has('is_active')
            ? filter_var($request->input('is_active'), FILTER_VALIDATE_BOOL)
            : false;

        $ids=$this->scopedWarehouseIds($request); $registers = $this->registers->list(
            $request->integer('warehouse_id') ?: null,
            $request->integer('outlet_id') ?: null,
            $onlyActive,
        )->whereIn('warehouse_id',$ids);

        return $this->ok($registers
            ->map(fn (CashRegister $register) => $this->registers->payload($register))
            ->all());
    }

    public function show(Request $request,CashRegister $cashRegister): JsonResponse
    { $this->assertWarehouseScope($request,$cashRegister->warehouse_id);
        return $this->ok($this->registers->payload(
            $cashRegister->load(['warehouse:id,code,name,outlet_id', 'outlet:id,code,name'])
        ));
    }

    public function store(CashRegisterRequest $request): JsonResponse
    { $this->assertWarehouseScope($request,$request->validated('warehouse_id') ?? \App\Models\Warehouse::where('outlet_id',$request->validated('outlet_id'))->value('id'));
        $register = $this->registers->create($request->validated());

        return $this->created($this->registers->payload($register), 'Caja creada correctamente.');
    }

    public function update(CashRegisterRequest $request, CashRegister $cashRegister): JsonResponse
    { $this->assertWarehouseScope($request,$cashRegister->warehouse_id); if($request->validated('warehouse_id')) $this->assertWarehouseScope($request,$request->validated('warehouse_id'));
        $register = $this->registers->update($cashRegister, $request->validated());

        return $this->ok($this->registers->payload($register), 'Caja actualizada correctamente.');
    }

    public function toggle(Request $request,CashRegister $cashRegister): JsonResponse
    { $this->assertWarehouseScope($request,$cashRegister->warehouse_id);
        $register = $this->registers->update($cashRegister, [
            'is_active' => ! $cashRegister->is_active,
        ]);

        return $this->ok($this->registers->payload($register),
            $register->is_active ? 'Caja activada.' : 'Caja desactivada.');
    }

    public function destroy(Request $request,CashRegister $cashRegister): JsonResponse
    { $this->assertWarehouseScope($request,$cashRegister->warehouse_id);
        $this->registers->delete($cashRegister);

        return $this->noContent();
    }
}
