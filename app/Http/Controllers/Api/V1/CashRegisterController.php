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
    use ApiResponder;

    public function __construct(private readonly CashRegisterService $registers) {}

    public function index(Request $request): JsonResponse
    {
        $onlyActive = $request->has('is_active')
            ? filter_var($request->input('is_active'), FILTER_VALIDATE_BOOL)
            : false;

        $registers = $this->registers->list(
            $request->integer('warehouse_id') ?: null,
            $request->integer('outlet_id') ?: null,
            $onlyActive,
        );

        return $this->ok($registers
            ->map(fn (CashRegister $register) => $this->registers->payload($register))
            ->all());
    }

    public function show(CashRegister $cashRegister): JsonResponse
    {
        return $this->ok($this->registers->payload(
            $cashRegister->load(['warehouse:id,code,name,outlet_id', 'outlet:id,code,name'])
        ));
    }

    public function store(CashRegisterRequest $request): JsonResponse
    {
        $register = $this->registers->create($request->validated());

        return $this->created($this->registers->payload($register), 'Caja creada correctamente.');
    }

    public function update(CashRegisterRequest $request, CashRegister $cashRegister): JsonResponse
    {
        $register = $this->registers->update($cashRegister, $request->validated());

        return $this->ok($this->registers->payload($register), 'Caja actualizada correctamente.');
    }

    public function toggle(CashRegister $cashRegister): JsonResponse
    {
        $register = $this->registers->update($cashRegister, [
            'is_active' => ! $cashRegister->is_active,
        ]);

        return $this->ok($this->registers->payload($register),
            $register->is_active ? 'Caja activada.' : 'Caja desactivada.');
    }

    public function destroy(CashRegister $cashRegister): JsonResponse
    {
        $this->registers->delete($cashRegister);

        return $this->noContent();
    }
}
