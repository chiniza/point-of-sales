<?php

namespace App\Services;

use App\Actions\Receivables\PayReceivableAction;
use App\Data\Receivables\PayReceivableData;
use App\Enums\PaymentApprovalStatus;
use App\Models\CashierShift;
use App\Models\Customer;
use App\Models\Receivable;
use App\Models\ReceivablePayment;
use App\Models\Rental;
use App\Models\RentalUnit;
use App\Models\ShiftCashMovement;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RentalService
{
    /** Métodos de cobro al entregar/devolver; pay_later = queda en CxC. */
    public const PAYMENT_METHODS = ['cash', 'card', 'bank_transfer', 'mercado_pago', 'pay_later'];

    public function __construct(private readonly ?AuditLogService $auditLogService = null) {}

    /**
     * $canOverride: permiso rentals-override. Sin él, rate_amount /
     * deposit_amount / late_fee_per_day / periods que difieran de la tarifa
     * de la unidad (y del cálculo de periodos) se rechazan; con él se
     * aplican y quedan en auditoría (P0-9).
     */
    public function create(array $data, ?int $userId = null, bool $canOverride = false): Rental
    {
        return DB::transaction(function () use ($data, $userId, $canOverride) {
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
            $defaults = [
                'rate_amount' => $unit->rateFor($rateType),
                'periods' => $this->periodsFor($rateType, $starts, $due),
                'deposit_amount' => (float) $unit->deposit_amount,
                'late_fee_per_day' => (float) $unit->late_fee_per_day,
            ];

            $overrides = [];
            foreach ($defaults as $field => $default) {
                if (isset($data[$field]) && (float) $data[$field] !== (float) $default) {
                    $overrides[$field] = $field === 'periods' ? (int) $data[$field] : (float) $data[$field];
                }
            }
            if ($overrides !== [] && ! $canOverride) {
                throw ValidationException::withMessages(
                    collect(array_keys($overrides))
                        ->mapWithKeys(fn ($field) => [$field => 'Cambiar la tarifa, depósito, mora o periodos de la unidad requiere el permiso rentals-override.'])
                        ->all()
                );
            }

            $rate = (float) ($overrides['rate_amount'] ?? $defaults['rate_amount']);
            if ($rate <= 0) {
                throw ValidationException::withMessages(['rate_amount' => 'La tarifa de renta debe ser mayor a cero.']);
            }
            $periods = max(1, (int) ($overrides['periods'] ?? $defaults['periods']));

            $rental = Rental::create([
                // Folio de la serie de la sucursal de salida (atómico, con lock).
                'folio' => app(DocumentSeriesService::class)->allocate('renta', $unit->warehouse_id),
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
                'deposit_amount' => (float) ($overrides['deposit_amount'] ?? $defaults['deposit_amount']),
                'late_fee_per_day' => (float) ($overrides['late_fee_per_day'] ?? $defaults['late_fee_per_day']),
                'notes' => $data['notes'] ?? null,
            ]);

            $unit->update(['status' => 'rentado']);

            // Cobro registrable (P0-9): cuenta por cobrar por renta +
            // depósito, vencida a la entrega, en la sucursal de salida.
            // El cobro se captura con el flujo de receivables (método,
            // cuenta, usuario, aprobación); no se inventa efectivo en
            // caja sin turno/método capturados. Al devolver/cancelar se
            // ajusta el total final contra lo pagado.
            $receivable = Receivable::create([
                'customer_id' => $customer->id,
                'transaction_id' => null,
                'warehouse_id' => $unit->warehouse_id,
                'invoice' => $rental->folio ?? 'RENTA-'.$rental->id,
                'total' => round((float) $rental->rent_total + (float) $rental->deposit_amount, 2),
                'paid' => 0,
                'due_date' => $starts->toDateString(),
                'status' => 'unpaid',
                'note' => 'Renta '.($rental->folio ?? '#'.$rental->id)
                    .': renta $'.number_format((float) $rental->rent_total, 2)
                    .' + depósito $'.number_format((float) $rental->deposit_amount, 2).'.',
            ]);
            $rental->update(['receivable_id' => $receivable->id]);

            // Método capturado al entregar: cash/card/transferencia/MP
            // cobran renta + depósito ya (efectivo postea al turno de
            // caja de la sucursal); pay_later o sin método queda en CxC
            // como antes. Sin turno abierto el efectivo se rechaza y la
            // renta no se crea: no se inventa dinero fuera de caja.
            $method = $data['payment_method'] ?? 'pay_later';
            if ($method !== 'pay_later' && $userId) {
                $amount = round((float) $receivable->total, 2);
                if ($amount > 0) {
                    $pending = $this->collect($receivable, $amount, $method, $userId, $unit->warehouse_id,
                        'Cobro al entregar renta '.($rental->folio ?? '#'.$rental->id).' (renta + depósito).', $data['bank_account_id'] ?? null);
                    $rental->payment_pending = $pending;
                    $rental->payment_method = $method;
                }
            }

            if ($overrides !== []) {
                ($this->auditLogService ?? app(AuditLogService::class))->log(
                    event: 'rental.override_applied',
                    module: 'rentals',
                    auditable: $rental,
                    description: 'Renta creada con tarifa/depósito/mora/periodos negociados fuera de la tarifa de la unidad.',
                    before: $defaults,
                    after: array_merge($defaults, $overrides),
                    actor: $userId ? User::find($userId) : null,
                );
            }

            $fresh = $rental->fresh(['unit.product', 'customer', 'warehouseOut', 'receivable']);
            $fresh->payment_method = $rental->payment_method ?? null;
            $fresh->payment_pending = (bool) ($rental->payment_pending ?? false);

            return $fresh;
        });
    }

    public function returnRental(Rental $rental, array $data, ?int $userId = null): Rental
    {
        return DB::transaction(function () use ($rental, $data, $userId) {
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

            // Total final de la obligación: renta + mora + daño. El
            // depósito pagado cubre mora/daño; si pagó de más, el
            // excedente es el depósito a regresar (deposit_returned).
            $this->syncReceivable(
                $rental,
                round((float) $rental->rent_total + $lateFee + $damage, 2),
                'Devolución registrada. Depósito a regresar: $'
                    .number_format((float) $rental->deposit_returned, 2).'.'
            );

            // Liquidación al devolver con método capturado: si falta
            // (mora/daño sobre lo pagado) se cobra; si sobra (depósito a
            // regresar) se devuelve y queda como pago negativo en la CxC.
            // Efectivo entra/sale del turno de la sucursal que recibe.
            // Sin método o pay_later, el saldo queda en CxC (como antes).
            $method = $data['payment_method'] ?? 'pay_later';
            if ($method !== 'pay_later' && $userId && $rental->receivable_id) {
                $receivable = Receivable::whereKey($rental->receivable_id)->lockForUpdate()->first();
                if ($receivable) {
                    $paid = round((float) $receivable->payments()->applied()->sum('amount'), 2);
                    $balance = round((float) $receivable->total - $paid, 2);
                    if ($balance > 0) {
                        $rental->payment_pending = $this->collect($receivable, $balance, $method, $userId, $warehouseReturnId,
                            'Cobro al devolver renta '.($rental->folio ?? '#'.$rental->id).' (mora/daño).', $data['bank_account_id'] ?? null);
                        $rental->settlement_amount = $balance;
                    } elseif ($balance < 0) {
                        $this->refund($receivable, -$balance, $method, $userId, $warehouseReturnId,
                            'Devolución de depósito renta '.($rental->folio ?? '#'.$rental->id).'.', $data['bank_account_id'] ?? null);
                        $rental->settlement_amount = $balance;
                        $this->syncReceivable($rental->fresh(), (float) $receivable->total,
                            'Depósito regresado al cliente por '.strtoupper($method).'.');
                    }
                    $rental->payment_method = $method;
                }
            }

            // Devolución entre sucursales: la unidad queda donde se recibió.
            $unit->update([
                'warehouse_id' => $warehouseReturnId,
                'status' => ! empty($data['to_maintenance']) || $damage > 0 ? 'mantenimiento' : 'disponible',
            ]);

            $fresh = $rental->fresh(['unit.product', 'customer', 'warehouseOut', 'warehouseReturn', 'receivable']);
            $fresh->payment_method = $rental->payment_method ?? null;
            $fresh->payment_pending = (bool) ($rental->payment_pending ?? false);
            $fresh->settlement_amount = $rental->settlement_amount ?? null;

            return $fresh;
        });
    }

    /**
     * Editar una unidad rentada no la libera ni la mueve de sucursal: eso
     * solo pasa registrando la devolución. Tampoco se marca 'rentado' a
     * mano sin renta. Con lock, igual en web y API (P0-9).
     */
    public function updateUnit(RentalUnit $unit, array $data): RentalUnit
    {
        return DB::transaction(function () use ($unit, $data) {
            $unit = RentalUnit::lockForUpdate()->findOrFail($unit->id);
            $hasActiveRental = $unit->status === 'rentado'
                || Rental::where('rental_unit_id', $unit->id)->where('status', 'activa')->exists();

            if ($hasActiveRental) {
                if (isset($data['status']) && $data['status'] !== 'rentado') {
                    throw ValidationException::withMessages(['status' => 'La unidad está rentada; registra la devolución primero.']);
                }
                if (isset($data['warehouse_id']) && (int) $data['warehouse_id'] !== (int) $unit->warehouse_id) {
                    throw ValidationException::withMessages(['warehouse_id' => 'La unidad está rentada; no se puede cambiar de sucursal hasta registrar la devolución.']);
                }
            } elseif (($data['status'] ?? null) === 'rentado') {
                throw ValidationException::withMessages(['status' => 'Una unidad solo pasa a rentada creando una renta.']);
            }

            $unit->update($data);

            return $unit->fresh(['product:id,title', 'warehouse:id,name']);
        });
    }

    /**
     * Periodos completos que cubren el plazo (ceil): 10 días por semana son
     * 2 semanas, 44 días por mes son 2 meses; un mes calendario exacto es 1.
     */
    public function periodsFor(string $rateType, Carbon $starts, Carbon $due): int
    {
        if ($rateType === 'semana' || $rateType === 'mes') {
            $periods = 1;
            while (($rateType === 'semana'
                ? $starts->copy()->addWeeks($periods)
                : $starts->copy()->addMonthsNoOverflow($periods))->lt($due)) {
                $periods++;
            }

            return $periods;
        }

        return max(1, (int) $starts->copy()->startOfDay()->diffInDays($due->copy()->startOfDay()));
    }

    public function cancel(Rental $rental): Rental
    {
        return DB::transaction(function () use ($rental) {
            $rental = Rental::lockForUpdate()->findOrFail($rental->id);
            if ($rental->status !== 'activa') {
                throw ValidationException::withMessages(['status' => 'Solo se puede cancelar una renta activa.']);
            }

            // Cancelar vencida no regresa el depósito completo: se descuenta
            // la mora acumulada, igual que en la devolución (P0-9).
            $now = now();
            $lateDays = $now->gt($rental->due_at)
                ? max(1, (int) $rental->due_at->copy()->startOfDay()->diffInDays($now->copy()->startOfDay()))
                : 0;
            $lateFee = round($lateDays * (float) $rental->late_fee_per_day, 2);

            $rental->update([
                'status' => 'cancelada',
                'late_days' => $lateDays,
                'late_fee' => $lateFee,
                'deposit_returned' => round(max(0, $rental->deposit_amount - $lateFee), 2),
            ]);
            // Al cancelar no se cobra la renta: la obligación final es
            // solo la mora acumulada. Si ya se pagó renta + depósito,
            // el excedente pagado es lo que se regresa al cliente.
            $this->syncReceivable(
                $rental,
                $lateFee,
                'Renta cancelada. Depósito a regresar: $'
                    .number_format((float) $rental->deposit_returned, 2)
                    .' (más la renta si ya se había pagado).'
            );

            RentalUnit::whereKey($rental->rental_unit_id)
                ->where('status', 'rentado')
                ->update(['status' => 'disponible']);

            return $rental->fresh(['unit.product', 'customer', 'receivable']);
        });
    }

    /**
     * Ajusta la receivable de la renta a su total final y re-deriva
     * pagado/estado desde los pagos aplicados (aprobados). Rentas
     * anteriores a la receivable (receivable_id null) no se tocan:
     * pudieron cobrarse fuera del sistema.
     */
    private function syncReceivable(Rental $rental, float $finalTotal, string $note): void
    {
        if (! $rental->receivable_id) {
            return;
        }

        $receivable = Receivable::whereKey($rental->receivable_id)
            ->lockForUpdate()
            ->first();

        if (! $receivable) {
            return;
        }

        $paid = round((float) $receivable->payments()->applied()->sum('amount'), 2);
        $remaining = round($finalTotal - $paid, 2);

        $receivable->update([
            'total' => $finalTotal,
            'paid' => $paid,
            'status' => $remaining <= 0
                ? 'paid'
                : ($paid > 0
                    ? 'partial'
                    : ($receivable->due_date && now()->gt($receivable->due_date) ? 'overdue' : 'unpaid')),
            'note' => trim(($receivable->note ? $receivable->note.' ' : '').$note),
        ]);
    }

    /**
     * Cobra contra la CxC de la renta con el flujo de receivables
     * (aprobación por umbral incluida); efectivo además postea entrada
     * al turno abierto del cajero en esa sucursal. Devuelve true si el
     * pago quedó pendiente de aprobación.
     */
    private function collect(Receivable $receivable, float $amount, string $method, int $userId, int $warehouseId, string $note, ?int $bankAccountId=null): bool
    {
        $shift = $method === 'cash' ? $this->requireShift($userId, $warehouseId) : null;

        $payment = app(PayReceivableAction::class)->record(
            $receivable,
            PayReceivableData::fromArray([
                'amount' => $amount,
                'method' => $method,
                'paid_at' => now()->toDateString(),
                'note' => $note,'bank_account_id'=>$bankAccountId,
            ]),
            User::findOrFail($userId),
            null,
        );

        if ($shift) {
            app(CashierShiftService::class)->recordCashMovement(
                $shift, User::findOrFail($userId), ShiftCashMovement::TYPE_IN, $amount, $note
            );
        }

        return $payment->approval_status === PaymentApprovalStatus::Pending;
    }

    /** Regresa dinero al cliente: pago negativo aplicado + salida de caja si es efectivo. */
    private function refund(Receivable $receivable, float $amount, string $method, int $userId, int $warehouseId, string $note, ?int $bankAccountId=null): void
    {
        $shift = $method === 'cash' ? $this->requireShift($userId, $warehouseId) : null;
        app(PaymentMethodPolicy::class)->assertAvailable(\App\Models\Warehouse::find($warehouseId)?->outlet,$method,'collect',$bankAccountId);
        ReceivablePayment::create([
            'receivable_id' => $receivable->id,
            'paid_at' => now()->toDateString(),
            'amount' => -round($amount, 2),
            'method' => $method,'bank_account_id'=>$bankAccountId,
            'user_id' => $userId,
            'note' => $note,
            'approval_status' => PaymentApprovalStatus::Approved->value,
        ]);

        if ($shift) {
            app(CashierShiftService::class)->recordCashMovement(
                $shift, User::findOrFail($userId), ShiftCashMovement::TYPE_OUT, $amount, $note
            );
        }
    }

    private function requireShift(int $userId, int $warehouseId): CashierShift
    {
        $shift = CashierShift::query()->open()->where('user_id', $userId)
            ->latest('opened_at')->lockForUpdate()->first();

        if (! $shift) {
            throw ValidationException::withMessages([
                'payment_method' => 'El efectivo de la renta se postea al turno de caja: abre tu turno o elige cobrar después (CxC).',
            ]);
        }
        if ($shift->warehouse_id && (int) $shift->warehouse_id !== $warehouseId) {
            throw ValidationException::withMessages([
                'payment_method' => 'Tu turno abierto es de otra sucursal; el efectivo debe entrar en la caja de la sucursal de la renta.',
            ]);
        }

        return $shift;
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
