<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Rental;
use App\Models\RentalUnit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RentalService
{
    public function create(array $data, ?int $userId = null): Rental
    {
        return DB::transaction(function () use ($data, $userId) {
            $unit = RentalUnit::lockForUpdate()->findOrFail($data['rental_unit_id']);
            if ($unit->status !== 'disponible') {
                throw ValidationException::withMessages(['rental_unit_id' => 'La unidad no está disponible (estado: '.$unit->status.').']);
            }

            $customer = Customer::findOrFail($data['customer_id']);
            if (in_array(strtoupper((string) $customer->rfc), ['XAXX010101000', 'XEXX010101000'], true)) {
                throw ValidationException::withMessages(['customer_id' => 'La renta requiere un cliente registrado, no Venta a Público.']);
            }

            $starts = Carbon::parse($data['starts_at'] ?? now());
            $due = Carbon::parse($data['due_at']);
            if ($due->lte($starts)) {
                throw ValidationException::withMessages(['due_at' => 'La fecha de devolución debe ser posterior a la entrega.']);
            }

            $rateType = $data['rate_type'] ?? 'dia';
            $rate = (float) ($data['rate_amount'] ?? $unit->rateFor($rateType));
            if ($rate <= 0) {
                throw ValidationException::withMessages(['rate_amount' => 'La tarifa de renta debe ser mayor a cero.']);
            }

            $days = max(1, (int) $starts->copy()->startOfDay()->diffInDays($due->copy()->startOfDay()));
            $periods = (int) ($data['periods'] ?? match ($rateType) {
                'semana' => max(1, (int) round($days / 7)),
                'mes' => max(1, (int) round($days / 30)),
                default => $days,
            });

            $rental = Rental::create([
                'rental_unit_id' => $unit->id,
                'customer_id' => $customer->id,
                'warehouse_out_id' => $unit->warehouse_id,
                'created_by' => $userId,
                'status' => 'activa',
                'starts_at' => $starts,
                'due_at' => $due,
                'rate_type' => $rateType,
                'rate_amount' => $rate,
                'periods' => max(1, $periods),
                'rent_total' => round($rate * max(1, $periods), 2),
                'deposit_amount' => (float) ($data['deposit_amount'] ?? $unit->deposit_amount),
                'late_fee_per_day' => (float) ($data['late_fee_per_day'] ?? $unit->late_fee_per_day),
                'notes' => $data['notes'] ?? null,
            ]);
            $rental->update(['folio' => 'REN-'.str_pad((string) $rental->id, 6, '0', STR_PAD_LEFT)]);

            $unit->update(['status' => 'rentado']);

            return $rental->fresh(['unit.product', 'customer', 'warehouseOut']);
        });
    }

    public function returnRental(Rental $rental, array $data): Rental
    {
        return DB::transaction(function () use ($rental, $data) {
            $rental = Rental::lockForUpdate()->findOrFail($rental->id);
            if ($rental->status !== 'activa') {
                throw ValidationException::withMessages(['status' => 'Solo se puede devolver una renta activa.']);
            }
            $unit = RentalUnit::lockForUpdate()->findOrFail($rental->rental_unit_id);

            $returnedAt = Carbon::parse($data['returned_at'] ?? now());
            $lateDays = $returnedAt->gt($rental->due_at)
                ? max(1, (int) $rental->due_at->copy()->startOfDay()->diffInDays($returnedAt->copy()->startOfDay()))
                : 0;
            $lateFee = round($lateDays * (float) $rental->late_fee_per_day, 2);
            $damage = (float) ($data['damage_charge'] ?? 0);
            $warehouseReturnId = (int) ($data['warehouse_return_id'] ?? $rental->warehouse_out_id);

            $rental->update([
                'status' => 'devuelta',
                'returned_at' => $returnedAt,
                'warehouse_return_id' => $warehouseReturnId,
                'late_days' => $lateDays,
                'late_fee' => $lateFee,
                'damage_charge' => $damage,
                'deposit_returned' => round(max(0, $rental->deposit_amount - $lateFee - $damage), 2),
                'return_condition' => $data['return_condition'] ?? null,
            ]);

            // Devolución entre sucursales: la unidad queda donde se recibió.
            $unit->update([
                'warehouse_id' => $warehouseReturnId,
                'status' => ! empty($data['to_maintenance']) || $damage > 0 ? 'mantenimiento' : 'disponible',
            ]);

            return $rental->fresh(['unit.product', 'customer', 'warehouseOut', 'warehouseReturn']);
        });
    }

    public function cancel(Rental $rental): Rental
    {
        return DB::transaction(function () use ($rental) {
            $rental = Rental::lockForUpdate()->findOrFail($rental->id);
            if ($rental->status !== 'activa') {
                throw ValidationException::withMessages(['status' => 'Solo se puede cancelar una renta activa.']);
            }
            $rental->update(['status' => 'cancelada', 'deposit_returned' => $rental->deposit_amount]);
            RentalUnit::whereKey($rental->rental_unit_id)->update(['status' => 'disponible']);

            return $rental->fresh(['unit.product', 'customer']);
        });
    }

    public function summary(): array
    {
        return [
            'disponibles' => RentalUnit::where('status', 'disponible')->count(),
            'rentadas' => RentalUnit::where('status', 'rentado')->count(),
            'mantenimiento' => RentalUnit::where('status', 'mantenimiento')->count(),
            'activas' => Rental::where('status', 'activa')->count(),
            'vencidas' => Rental::where('status', 'activa')->where('due_at', '<', now())->count(),
            'depositos_retenidos' => (float) Rental::where('status', 'activa')->sum('deposit_amount'),
        ];
    }
}
