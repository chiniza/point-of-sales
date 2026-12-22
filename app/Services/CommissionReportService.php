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

        $transactions = Transaction::query()
            ->with(['commissions.user:id,name', 'priceList:id,name,commission_rate'])
            ->where('payment_status', PaymentStatus::Paid)
            ->whereBetween('created_at', [$selected['start'].' 00:00:00', $selected['end'].' 23:59:59'])
            ->orderByDesc('created_at')
            ->get(['id', 'invoice', 'cashier_id', 'salesperson_id', 'grand_total', 'tax_total', 'shipping_cost', 'commission_rate', 'commission_is_shared', 'price_list_id', 'created_at']);

        $returns = SalesReturn::query()
            ->where('status', SalesReturnStatus::Completed)
            ->whereIn('transaction_id', $transactions->pluck('id'))
            ->get(['transaction_id', 'total_return_amount'])
            ->groupBy('transaction_id');

        $users = User::orderBy('name')->get(['id', 'name', 'commission_rate']);
        $agg = [];
        $sales = [];
        foreach ($transactions as $t) {
            $ret = (int) ($returns->get($t->id)?->sum('total_return_amount') ?? 0);
            // Comisión antes de IVA: base = total - IVA - envío; devolución se descuenta proporcional a esa base.
            $base = $t->commissionableBase();
            $retNet = $t->grand_total > 0 ? $base * min($ret, $t->grand_total) / $t->grand_total : 0;
            $net = max(0, $base - $retNet);
            $splits = $t->commissions->isNotEmpty() ? $t->commissions : collect([(object) [
                'user_id' => $t->salesperson_id ?? $t->cashier_id,
                'share_percent' => 100,
                'commission_rate' => $t->commission_rate ?? 2.5,
                'user' => $users->firstWhere('id', $t->salesperson_id ?? $t->cashier_id),
            ]]);
            $sales[] = [
                'id' => $t->id, 'invoice' => $t->invoice, 'date' => $t->created_at->toDateString(),
                'grand_total' => $t->grand_total, 'tax_total' => (int) $t->tax_total, 'base' => round($base, 2), 'returns_total' => round($retNet, 2), 'net' => round($net, 2),
                'commission_is_shared' => (bool) $t->commission_is_shared || $splits->count() > 1,
                'price_list' => $t->priceList ? ['id' => $t->priceList->id, 'name' => $t->priceList->name,
                    'commission_rate' => $t->priceList->commission_rate !== null ? (float) $t->priceList->commission_rate : null] : null,
                'splits' => $splits->map(fn ($s) => [
                    'user_id' => $s->user_id, 'name' => $s->user?->name,
                    'share_percent' => (float) $s->share_percent,
                    'commission_rate' => (float) $s->commission_rate,
                    'commission' => round($net * $s->share_percent / 100 * $s->commission_rate / 100, 2),
                ])->values(),
            ];
            foreach ($splits as $s) {
                if (! $s->user_id) {
                    continue;
                }
                $agg[$s->user_id] ??= ['id' => $s->user_id, 'name' => $s->user?->name, 'sales_count' => 0, 'sales_total' => 0.0, 'returns_total' => 0.0, 'commissionable' => 0.0, 'commission' => 0.0];
                $share = $s->share_percent / 100;
                $agg[$s->user_id]['sales_count']++;
                $agg[$s->user_id]['sales_total'] += $base * $share;
                $agg[$s->user_id]['returns_total'] += $retNet * $share;
                $agg[$s->user_id]['commissionable'] += $net * $share;
                $agg[$s->user_id]['commission'] += $net * $share * $s->commission_rate / 100;
            }
        }
        if ($sellerId) {
            $agg = array_filter($agg, fn ($r) => $r['id'] === $sellerId);
            $sales = array_values(array_filter($sales, fn ($sale) => collect($sale['splits'])->contains('user_id', $sellerId)));
        }
        $rows = collect($agg)->map(fn ($r) => [...$r,
            'commission_rate' => (float) ($users->firstWhere('id', $r['id'])?->commission_rate ?? 2.5),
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
            $rate = $split['commission_rate'] ?? $listRate ?? User::whereKey($split['user_id'])->value('commission_rate') ?? 2.5;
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
