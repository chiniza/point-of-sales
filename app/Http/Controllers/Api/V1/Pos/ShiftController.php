<?php

namespace App\Http\Controllers\Api\V1\Pos;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\CloseShiftRequest;
use App\Http\Requests\Pos\OpenShiftRequest;
use App\Http\Resources\CashierShiftResource;
use App\Http\Traits\ApiResponder;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\OutletAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ShiftController extends Controller
{
    use ApiResponder;

    public function __construct(
        private readonly CashierShiftService $cashierShiftService,
        private readonly OutletAccessService $outletAccessService,
    ) {}

    public function currentShift(Request $request): JsonResponse
    {
        $shift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);

        return $this->ok([
            'shift' => $shift ? new CashierShiftResource($shift->load('warehouse')) : null,
        ]);
    }

    public function openShift(OpenShiftRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $warehouseId = $validated['warehouse_id'] ?? null;
        if (! $warehouseId) {
            $warehouse = $this->outletAccessService->salesWarehousesFor($request->user())->first();
            $warehouseId = $warehouse?->id;
        }

        if (! $this->outletAccessService->canSellAtWarehouse(
            $request->user(),
            $warehouseId ? Warehouse::find($warehouseId) : null
        )) {
            return $this->forbidden('Esta sucursal no puede ser usada por este usuario.');
        }

        try {
            $shift = $this->cashierShiftService->openShift(
                cashier: $request->user(),
                actor: $request->user(),
                openingCash: (int) $validated['opening_cash'],
                notes: $validated['notes'] ?? null,
                warehouseId: $warehouseId,
            );
        } catch (ValidationException $e) {
            return $this->validationError($e->errors(), $e->getMessage());
        }

        return $this->created(
            new CashierShiftResource($shift->load('warehouse')),
            'Turno de caja se abrió correctamente'
        );
    }

    public function closeShift(CloseShiftRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $shift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);

        if (! $shift) {
            return $this->error('No hay un turno activo.', 422);
        }

        try {
            $closed = $this->cashierShiftService->closeShift(
                shift: $shift,
                actor: $request->user(),
                actualCash: (int) $validated['closing_cash'],
                closeNotes: $validated['notes'] ?? null,
            );
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->ok(
            new CashierShiftResource($closed->load('warehouse')),
            'Turno de caja se cerró correctamente'
        );
    }
}
