<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\SalesReturnStatus;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Comisiones de vendedores: reporte quincenal, tasas por vendedor y
 * reparto por venta. Compartido por el dashboard y la API REST.
 */
class CommissionReportService
{
    /** Quincenas TMHC: 1-15 paga el 22; 16-fin de mes paga el 7 del siguiente. */
    public static function periodFor(Carbon $date): array
    {
        if ($date->day <= 15) {
            $start = $date->copy()->startOfMonth();
            $end = $date->copy()->startOfMonth()->addDays(14);
            $pay = $date->copy()->startOfMonth()->addDays(21);
        } else {
            $start = $date->copy()->startOfMonth()->addDays(15);
            $end = $date->copy()->endOfMonth()->startOfDay();
            $pay = $date->copy()->addMonthNoOverflow()->startOfMonth()->addDays(6);
        }

        return [
            'key' => $start->toDateString(),
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'pay_date' => $pay->toDateString(),
            'label' => $start->format('d/m/Y').' – '.$end->format('d/m/Y'),
        ];
    }

    public static function periods(): array
    {
        $periods = [];
        $cursor = now()->subMonths(3)->startOfMonth();
        for ($i = 0; $i < 8; $i++) {
            $periods[] = self::periodFor($cursor->copy());
            $periods[] = self::periodFor($cursor->copy()->addDays(15));
            $cursor->addMonthNoOverflow();
        }
        $today = now()->toDateString();
        foreach ($periods as &$p) {
            $p['is_current'] = $today >= $p['start'] && $today <= $p['end'];
            $p['is_next_payment'] = false;
        }
        foreach ($periods as &$p) {
            if ($p['pay_date'] >= $today) {
                $p['is_next_payment'] = true;
                break;
            }
        }

        return array_reverse($periods);
    }

    /** Reporte quincenal por vendedor (dashboard y API comparten esta forma). */
    public function report(?string $periodKey = null, ?int $sellerId = null): array
    {
        $periods = self::periods();
        $selected = collect($periods)->firstWhere('key', $periodKey)
            ?? collect($periods)->firstWhere('is_current', true)
            ?? $periods[0];

        // El periodo lo manda la fecha de cobro completo (paid_at), no la
        // de creación: un crédito cobrado la quincena siguiente comisiona
        // en la quincena del cobro. Ventas legacy sin paid_at: creación.
        $columns = ['id', 'invoice', 'cashier_id', 'salesperson_id', 'grand_total', 'tax_total', 'tax_rate',
            'shipping_cost', 'delivery_shipping_cost', 'shipping_included_in_total', 'delivery_type',
            'discount', 'loyalty_discount_total', 'customer_voucher_discount',
            'commissionable_base', 'commission_rate', 'commission_is_shared', 'price_list_id',
            'payment_status', 'paid_at', 'created_at'];
        $transactions = Transaction::query()
            ->with(['commissions.user:id,name', 'priceList:id,name,commission_rate'])
            ->where('payment_status', PaymentStatus::Paid)
            ->whereRaw('COALESCE(paid_at, created_at) BETWEEN ? AND ?', [$selected['start'].' 00:00:00', $selected['end'].' 23:59:59'])
            ->orderByRaw('COALESCE(paid_at, created_at) DESC')
            ->get($columns);

        // Devoluciones que alcanzan a descontarse en este periodo: las
        // completadas hasta la fecha de pago de la quincena. Una posterior
        // no reescribe un periodo ya pagado; entra como ajuste negativo en
        // el periodo en que se completó (abajo).
        $returns = SalesReturn::query()
            ->where('status', SalesReturnStatus::Completed)
            ->whereIn('transaction_id', $transactions->pluck('id'))
            ->whereRaw('COALESCE(completed_at, created_at) <= ?', [$selected['pay_date'].' 23:59:59'])
            ->get(['transaction_id', 'total_return_amount'])
            ->groupBy('transaction_id');

        $users = User::orderBy('name')->get(['id', 'name', 'commission_rate']);
        $agg = [];
        $sales = [];
        $addEntry = function (Transaction $t, float $base, float $retNet, float $net, string $date, bool $isAdjustment) use (&$agg, &$sales, $users) {
            $splits = $t->commissions->isNotEmpty() ? $t->commissions : collect([(object) [
                'user_id' => $t->salesperson_id ?? $t->cashier_id,
                'share_percent' => 100,
                // Sin snapshot no se inventa un % retroactivo.
                'commission_rate' => $t->commission_rate ?? 0,
                'user' => $users->firstWhere('id', $t->salesperson_id ?? $t->cashier_id),
            ]]);
            // Suma de líneas: cada línea y cada reparto se redondea a
            // centavos UNA vez y los totales por vendedor/resumen son la
            // suma exacta de esos centavos mostrados. Antes el agregado
            // sumaba sin redondear y el total podía diferir por centavos
            // de la suma de líneas del reporte (lo que se paga no cuadraba
            // con lo que se ve).
            $base = round($base, 2);
            $retNet = round($retNet, 2);
            $net = $isAdjustment ? round(-$retNet, 2) : round(max(0, $base - $retNet), 2);
            $splitRows = [];
            $allocated = ['sales_total' => 0.0, 'returns_total' => 0.0, 'commissionable' => 0.0];
            $lastIndex = $splits->count() - 1;
            foreach ($splits->values() as $i => $s) {
                $share = (float) $s->share_percent / 100;
                // Último reparto absorbe el residuo de redondeo de la
                // base: la suma de repartos es exactamente la línea.
                $amounts = [];
                foreach (['sales_total' => $base, 'returns_total' => $retNet, 'commissionable' => $net] as $key => $total) {
                    $amounts[$key] = $i === $lastIndex
                        ? round($total - $allocated[$key], 2)
                        : round($total * $share, 2);
                    $allocated[$key] = round($allocated[$key] + $amounts[$key], 2);
                }
                $splitRows[] = [
                    'user_id' => $s->user_id, 'name' => $s->user?->name,
                    'share_percent' => (float) $s->share_percent,
                    'commission_rate' => (float) $s->commission_rate,
                    'commissionable' => $amounts['commissionable'],
                    'commission' => round($amounts['commissionable'] * (float) $s->commission_rate / 100, 2),
                    '_sales_total' => $amounts['sales_total'],
                    '_returns_total' => $amounts['returns_total'],
                ];
            }
            $sales[] = [
                'id' => $t->id, 'invoice' => $t->invoice, 'date' => $date,
                'paid_at' => $t->paid_at?->toDateString(),
                'is_return_adjustment' => $isAdjustment,
                'grand_total' => $t->grand_total, 'tax_total' => (int) $t->tax_total, 'base' => $base, 'returns_total' => $retNet, 'net' => $net,
                'commission_is_shared' => (bool) $t->commission_is_shared || $splits->count() > 1,
                'price_list' => $t->priceList ? ['id' => $t->priceList->id, 'name' => $t->priceList->name,
                    'commission_rate' => $t->priceList->commission_rate !== null ? (float) $t->priceList->commission_rate : null] : null,
                'splits' => collect($splitRows)->map(fn ($r) => collect($r)->except(['_sales_total', '_returns_total'])->all())->values(),
            ];
            foreach ($splitRows as $r) {
                if (! $r['user_id']) {
                    continue;
                }
                $agg[$r['user_id']] ??= ['id' => $r['user_id'], 'name' => $r['name'], 'sales_count' => 0, 'sales_total' => 0.0, 'returns_total' => 0.0, 'commissionable' => 0.0, 'commission' => 0.0];
                if (! $isAdjustment) {
                    $agg[$r['user_id']]['sales_count']++;
                }
                $agg[$r['user_id']]['sales_total'] = round($agg[$r['user_id']]['sales_total'] + $r['_sales_total'], 2);
                $agg[$r['user_id']]['returns_total'] = round($agg[$r['user_id']]['returns_total'] + $r['_returns_total'], 2);
                $agg[$r['user_id']]['commissionable'] = round($agg[$r['user_id']]['commissionable'] + $r['commissionable'], 2);
                $agg[$r['user_id']]['commission'] = round($agg[$r['user_id']]['commission'] + $r['commission'], 2);
            }
        };

        foreach ($transactions as $t) {
            $ret = (int) ($returns->get($t->id)?->sum('total_return_amount') ?? 0);
            // Base sin IVA, sin envío, con descuento (snapshot o legacy);
            // la devolución se descuenta proporcional a esa base.
            $base = $t->commissionableBase();
            $retNet = $t->grand_total > 0 ? $base * min($ret, $t->grand_total) / $t->grand_total : 0;
            $addEntry($t, $base, $retNet, max(0, $base - $retNet), $t->commissionDate()->toDateString(), false);
        }

        // Ajustes: devoluciones completadas en este periodo de ventas cuyo
        // periodo ya se pagó antes de la devolución.
        $adjustmentReturns = SalesReturn::query()
            ->where('status', SalesReturnStatus::Completed)
            ->whereRaw('COALESCE(completed_at, created_at) BETWEEN ? AND ?', [$selected['start'].' 00:00:00', $selected['end'].' 23:59:59'])
            ->whereHas('transaction', fn ($q) => $q->where('payment_status', PaymentStatus::Paid))
            ->with(['transaction' => fn ($q) => $q->select($columns)->with(['commissions.user:id,name', 'priceList:id,name,commission_rate'])])
            ->get(['id', 'transaction_id', 'total_return_amount', 'completed_at', 'created_at'])
            ->filter(function ($return) {
                $t = $return->transaction;
                if (! $t || ! $t->commissionDate()) {
                    return false;
                }
                $returnDate = ($return->completed_at ?? $return->created_at)->toDateString();

                return self::periodFor(Carbon::parse($t->commissionDate()))['pay_date'] < $returnDate;
            })
            ->groupBy('transaction_id');
        foreach ($adjustmentReturns as $transactionId => $group) {
            $t = $group->first()->transaction;
            $base = $t->commissionableBase();
            $prior = (int) SalesReturn::query()
                ->where('status', SalesReturnStatus::Completed)
                ->where('transaction_id', $transactionId)
                ->whereRaw('COALESCE(completed_at, created_at) < ?', [$selected['start'].' 00:00:00'])
                ->sum('total_return_amount');
            $current = (int) $group->sum('total_return_amount');
            $retNet = $t->grand_total > 0
                ? $base * (min($prior + $current, $t->grand_total) - min($prior, $t->grand_total)) / $t->grand_total
                : 0;
            if ($retNet <= 0) {
                continue;
            }
            $date = $group->map(fn ($r) => $r->completed_at ?? $r->created_at)->max()->toDateString();
            $addEntry($t, 0.0, $retNet, -$retNet, $date, true);
        }
        if ($sellerId) {
            $agg = array_filter($agg, fn ($r) => $r['id'] === $sellerId);
            $sales = array_values(array_filter($sales, fn ($sale) => collect($sale['splits'])->contains('user_id', $sellerId)));
        }
        $rows = collect($agg)->map(fn ($r) => [...$r,
            'commission_rate' => (float) ($users->firstWhere('id', $r['id'])?->commission_rate ?? 0),
            'sales_total' => round($r['sales_total'], 2), 'returns_total' => round($r['returns_total'], 2),
            'commissionable' => round($r['commissionable'], 2), 'commission' => round($r['commission'], 2),
        ])->sortByDesc('commission')->values();

        return [
            'rows' => $rows, 'sales' => $sales, 'sellers' => $users,
            'periods' => $periods, 'period' => $selected, 'selected_seller' => $sellerId,
            'summary' => [
                'sales_total' => round($rows->sum('sales_total'), 2),
                'commissionable' => round($rows->sum('commissionable'), 2),
                'commission' => round($rows->sum('commission'), 2),
            ],
        ];
    }

    /** @param array<int, array{id: int, commission_rate: numeric}> $rates */
    public function updateRates(array $rates): void
    {
        foreach ($rates as $rate) {
            User::whereKey($rate['id'])->update(['commission_rate' => $rate['commission_rate']]);
        }
    }

    /** Ajuste por venta (ej. mayoreo menor %) y reparto entre vendedores = 100%. */
    /** @param array<int, array{user_id: int, share_percent: numeric, commission_rate?: numeric|null}> $splits */
    public function updateSale(Transaction $transaction, array $splits, ?bool $isShared = null): Transaction
    {
        // Cierre de periodo: si la quincena de cobro ya se pagó, el reparto
        // no se reescribe. Una venta a crédito aún no cobrada no tiene
        // periodo asignado y sí se puede ajustar.
        $status = $transaction->payment_status instanceof PaymentStatus
            ? $transaction->payment_status->value
            : $transaction->payment_status;
        if ($status === PaymentStatus::Paid->value && $transaction->commissionDate()) {
            $period = self::periodFor(Carbon::parse($transaction->commissionDate()));
            if ($period['pay_date'] < now()->toDateString()) {
                throw ValidationException::withMessages([
                    'splits' => "El periodo de esta venta ({$period['label']}) ya se pagó el {$period['pay_date']}; el reparto de comisión ya no se puede editar.",
                ]);
            }
        }
        if (abs(collect($splits)->sum('share_percent') - 100) > 0.01) {
            throw ValidationException::withMessages(['splits' => __('messages.commissions.shares_must_sum_100')]);
        }
        $isShared ??= count($splits) > 1;
        if (! $isShared && count($splits) > 1) {
            throw ValidationException::withMessages(['is_shared' => __('messages.commissions.shared_required_for_split')]);
        }
        // % en blanco en una parte: % de la lista aplicada, si no el del vendedor.
        $listRate = $transaction->price_list_id
            ? \App\Models\PriceList::whereKey($transaction->price_list_id)->value('commission_rate')
            : null;
        $transaction->commissions()->delete();
        foreach ($splits as $split) {
            // % en blanco del vendedor original: el snapshot de la venta,
            // no su % actual (que pudo cambiar después de vender).
            $snapshotRate = (int) $split['user_id'] === (int) $transaction->salesperson_id
                ? $transaction->commission_rate
                : null;
            $rate = $split['commission_rate'] ?? $snapshotRate ?? $listRate
                ?? User::whereKey($split['user_id'])->value('commission_rate') ?? 0;
            $transaction->commissions()->create([
                'user_id' => $split['user_id'],
                'share_percent' => $split['share_percent'],
                'commission_rate' => $rate,
                'commission_amount' => round($transaction->commissionableBase() * $split['share_percent'] / 100 * $rate / 100, 2),
            ]);
        }
        $first = $splits[0];
        $transaction->update([
            'salesperson_id' => $first['user_id'],
            'commission_rate' => $first['commission_rate'] ?? $listRate ?? $transaction->commission_rate,
            'commission_amount' => round($transaction->commissions()->sum('commission_amount'), 2),
            'commission_is_shared' => $isShared,
        ]);

        return $transaction->fresh()->load('commissions.user:id,name');
    }
}
