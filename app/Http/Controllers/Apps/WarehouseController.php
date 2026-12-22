<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\Warehouse\StoreWarehouseRequest;
use App\Http\Requests\Warehouse\UpdateWarehouseRequest;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use App\Services\OutletAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class WarehouseController extends Controller
{
    public function __construct(
        private readonly OutletAccessService $outletAccessService,
        private readonly AuditLogService $auditLogService,
    ) {}

    private function auditPayload(Warehouse $warehouse): array
    {
        return $this->auditLogService->only($warehouse->toArray(), [
            'code', 'name', 'type', 'address', 'phone', 'is_active', 'outlet_id', 'sort_order',
        ]);
    }

    public function index(): RedirectResponse
    {
        return redirect()->route('settings.outlets.index');
    }

    public function store(StoreWarehouseRequest $request)
    {
        $validated = $request->validated();

        $outlet = $request->user()->isSuperAdmin()
            ? (Outlet::find($validated['outlet_id'] ?? null) ?? $this->outletAccessService->activeOutlet($request))
            : $this->outletAccessService->activeOutlet($request);

        if (! $outlet) {
            return back()->withErrors(['outlet_id' => 'Sucursal no encontrada.']);
        }

        abort_unless($request->user()->isSuperAdmin() || $request->user()->outlets()->whereKey($outlet->id)->exists(), 403);
        $validated['outlet_id'] = $outlet->id;

        $warehouse = DB::transaction(function () use ($validated) {
            $warehouse = Warehouse::create($validated);
            $this->ensureSingleMain($warehouse);

            return $warehouse;
        });

        // Sync all existing products to this warehouse with 0 stock
        $productIds = Product::pluck('id');
        $warehouse->products()->syncWithPivotValues(
            $productIds,
            ['stock' => 0]
        );

        $this->auditLogService->log(
            event: 'warehouse.created',
            module: 'warehouses',
            auditable: $warehouse,
            description: 'Almacén nuevo creado.',
            after: $this->auditPayload($warehouse->fresh()),
        );

        return back()->with('success', 'Almacén agregado correctamente.');
    }

    public function update(UpdateWarehouseRequest $request, Warehouse $warehouse)
    {
        abort_unless($this->outletAccessService->canUseWarehouse($request->user(), $warehouse), 404);
        $validated = $request->validated();

        // El almacén principal sí se puede cambiar: al marcar otro como
        // principal, el anterior pasa a sucursal (uno solo, ver abajo).
        if ($warehouse->type === 'main' && ($validated['type'] ?? $warehouse->type) !== 'main'
            && ! Warehouse::where('type', 'main')->whereKeyNot($warehouse->id)->exists()) {
            return back()->with('error', 'Debe quedar un almacén principal: marca primero otra sucursal como principal.');
        }

        if (array_key_exists('is_active', $validated)
            && ! $validated['is_active']
            && $this->outletAccessService->hasOpenShift($warehouse)) {
            return back()->with('error', 'Cierra el turno activo antes de desactivar el almacén.');
        }

        $before = $this->auditPayload($warehouse);

        DB::transaction(function () use ($warehouse, $validated) {
            $warehouse->update($validated);
            $this->ensureSingleMain($warehouse);
        });

        $this->auditLogService->log(
            event: 'warehouse.updated',
            module: 'warehouses',
            auditable: $warehouse,
            description: 'Almacén actualizado.',
            before: $before,
            after: $this->auditPayload($warehouse->fresh()),
        );

        return back()->with('success', 'Almacén actualizado correctamente.');
    }

    /** Un solo almacén principal: los demás pasan a tipo sucursal. */
    private function ensureSingleMain(Warehouse $warehouse): void
    {
        if ($warehouse->type === 'main') {
            Warehouse::where('type', 'main')
                ->whereKeyNot($warehouse->id)
                ->update(['type' => 'branch']);
        }
    }

    public function destroy(Warehouse $warehouse)
    {
        abort_unless($this->outletAccessService->canUseWarehouse(request()->user(), $warehouse), 404);
        if ($warehouse->type === 'main') {
            return back()->with('error', 'El almacén principal no se puede eliminar; marca otro como principal primero.');
        }

        $totalStock = $warehouse->products()->sum('product_warehouse.stock');
        if ($totalStock > 0) {
            return back()->with('error', 'El almacén aún tiene existencia. Traspásala primero.');
        }

        if ($this->outletAccessService->hasWarehouseHistory($warehouse)) {
            return back()->with('error', 'El almacén tiene historial operativo y no se puede eliminar. Desactívalo en su lugar.');
        }

        $before = $this->auditPayload($warehouse);

        $warehouse->delete();

        $this->auditLogService->log(
            event: 'warehouse.deleted',
            module: 'warehouses',
            auditable: $warehouse,
            description: 'Almacén eliminado.',
            before: $before,
        );

        return back()->with('success', 'Almacén eliminado correctamente.');
    }
}
