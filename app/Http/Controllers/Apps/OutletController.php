<?php

namespace App\Http\Controllers\Apps;

use App\Actions\Outlets\CreateOutletAction;
use App\Data\Outlets\CreateOutletData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Outlet\StoreOutletRequest;
use App\Http\Requests\Outlet\UpdateOutletRequest;
use App\Models\Outlet;
use App\Queries\Outlets\OutletQuery;
use App\Services\AuditLogService;
use App\Support\Appearance\Appearance;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class OutletController extends Controller
{
    public function __construct(
        protected readonly OutletQuery $outletQuery,
        protected readonly CreateOutletAction $createOutletAction,
        protected readonly AuditLogService $auditLogService,
    ) {}

    public function index(): Response
    {
        $outlets = $this->outletQuery->accessibleOutlets(request()->user());

        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/Settings/Outlets/Index'), ['outlets' => $outlets]);
    }

    public function store(StoreOutletRequest $request): RedirectResponse
    {
        $outlet = $this->createOutletAction->execute(
            CreateOutletData::fromArray($request->validated()),
            $request->user(),
        );

        $this->auditLogService->log(
            event: 'outlet.created',
            module: 'outlets',
            auditable: $outlet,
            description: 'Sucursal nueva se creó.',
            after: $this->auditPayload($outlet->fresh()),
        );

        return to_route('settings.outlets.index')->with('success', 'Sucursal se creó correctamente.');
    }

    public function update(UpdateOutletRequest $request, Outlet $outlet): RedirectResponse
    {
        $this->outletQuery->ensureAccess($request->user(), $outlet);
        $data = $request->validated();

        $isActive = (bool) ($data['is_active'] ?? $outlet->is_active);
        $isSalesEnabled = strtoupper($data['code']) === 'PRINCIPAL' && Outlet::count() > 1
            ? false
            : (bool) ($data['is_sales_enabled'] ?? $outlet->is_sales_enabled);

        if ((! $isActive || ! $isSalesEnabled) && $this->outletQuery->hasOpenShift($outlet)) {
            return back()->with('error', 'Cierra todos los turnos activos antes de desactivar la sucursal o las ventas.');
        }

        $before = $this->auditPayload($outlet);

        $outlet->update([
            'code' => strtoupper($data['code']),
            'name' => $data['name'],
            'address' => $data['address'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'is_active' => $isActive,
            'is_sales_enabled' => $isSalesEnabled,
        ]);

        $this->auditLogService->log(
            event: 'outlet.updated',
            module: 'outlets',
            auditable: $outlet,
            description: 'Sucursal se actualizó.',
            before: $before,
            after: $this->auditPayload($outlet->fresh()),
        );

        return back()->with('success', 'Sucursal se actualizó correctamente.');
    }

    public function destroy(Outlet $outlet): RedirectResponse
    {
        $this->outletQuery->ensureAccess(request()->user(), $outlet);

        if ($outlet->code === 'PRINCIPAL' || $this->outletQuery->hasOperationalHistory($outlet)) {
            return back()->with('error', 'Una sucursal ya usada no se puede eliminar. Desactívala en su lugar.');
        }

        $before = $this->auditPayload($outlet);

        $outlet->delete();

        $this->auditLogService->log(
            event: 'outlet.deleted',
            module: 'outlets',
            auditable: $outlet,
            description: 'Sucursal se eliminó.',
            before: $before,
        );

        return back()->with('success', 'Sucursal se eliminó correctamente.');
    }

    private function auditPayload(Outlet $outlet): array
    {
        return $this->auditLogService->only($outlet->toArray(), [
            'code', 'name', 'address', 'phone', 'email', 'is_active', 'is_sales_enabled',
        ]);
    }
}
