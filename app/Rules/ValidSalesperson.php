<?php

namespace App\Rules;

use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\User;
use App\Services\OutletAccessService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * salesperson_id solo puede ser un vendedor (permiso pos-access: cajero,
 * gerente o super-admin) de la sucursal donde se vende. Antes aceptaba
 * cualquier usuario y se desviaba comisión/meta a otra persona/sucursal
 * (P0-6). La sucursal de la venta es la del turno abierto del cajero;
 * sin turno, debe compartir sucursal con el cajero.
 */
class ValidSalesperson implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $salesperson = User::find($value);
        if (! $salesperson || ! $salesperson->can('pos-access')) {
            $fail('El vendedor seleccionado no es un usuario vendedor válido.');

            return;
        }

        if ($salesperson->isSuperAdmin()) {
            return;
        }

        $cashier = auth()->user();
        if (! $cashier instanceof User) {
            return;
        }

        $shiftWarehouse = CashierShift::query()
            ->with('warehouse')
            ->open()
            ->where('user_id', $cashier->id)
            ->latest('opened_at')
            ->first()?->warehouse;

        if ($shiftWarehouse) {
            if (! app(OutletAccessService::class)->canUseWarehouse($salesperson, $shiftWarehouse)) {
                $fail('El vendedor seleccionado no pertenece a la sucursal de la venta.');
            }

            return;
        }

        // Sin turno abierto todavía: misma sucursal que el cajero, salvo
        // instalación legacy de una sola sucursal sin asignaciones.
        $salespersonOutlets = $salesperson->outlets()->pluck('outlets.id');
        $cashierOutlets = $cashier->isSuperAdmin()
            ? Outlet::active()->pluck('id')
            : $cashier->outlets()->pluck('outlets.id');

        if ($salespersonOutlets->isEmpty() || $cashierOutlets->isEmpty()) {
            if (Outlet::active()->count() > 1) {
                $fail('El vendedor seleccionado no pertenece a la sucursal de la venta.');
            }

            return;
        }

        if ($salespersonOutlets->intersect($cashierOutlets)->isEmpty()) {
            $fail('El vendedor seleccionado no pertenece a la sucursal de la venta.');
        }
    }
}
