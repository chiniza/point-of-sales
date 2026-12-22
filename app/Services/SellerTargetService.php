<?php
namespace App\Services;
use App\Enums\PaymentStatus;
use App\Enums\SalesReturnStatus;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
/** Metas mensuales por vendedor: avance = ventas netas sin IVA del mes, atribuidas por reparto de comisión. */
class SellerTargetService
{
    public function progress(?Carbon $month = null, $warehouseIds = null, bool $includeLegacy = false): array
    {
        $month ??= now();
        $query = Transaction::query()->with('commissions')
            ->where('payment_status', PaymentStatus::Paid)
            ->whereBetween('created_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()]);
        if ($warehouseIds !== null) {
            $query->where(fn ($q) => $q->whereIn('warehouse_id', $warehouseIds)->when($includeLegacy, fn ($q2) => $q2->orWhereNull('warehouse_id')));
        }
        $transactions = $query->get(['id','cashier_id','salesperson_id','grand_total','tax_total','shipping_cost']);
        $returns = SalesReturn::query()
            ->where('status', SalesReturnStatus::Completed)
            ->whereIn('transaction_id', $transactions->pluck('id'))
            ->get(['transaction_id', 'total_return_amount'])
            ->groupBy('transaction_id');
        $sold = [];
        foreach ($transactions as $t) {
            // Ventas netas sin IVA ni envío: base comisionable menos devoluciones
            // completadas, descontadas en la misma proporción sin IVA/envío.
            $base = $t->commissionableBase();
            $ret = (float) ($returns->get($t->id)?->sum('total_return_amount') ?? 0);
            $retNet = $t->grand_total > 0 ? $base * min($ret, $t->grand_total) / $t->grand_total : 0;
            $base = max(0, $base - $retNet);
            $splits = $t->commissions->isNotEmpty() ? $t->commissions
                : collect([(object)['user_id' => $t->salesperson_id ?? $t->cashier_id, 'share_percent' => 100]]);
            foreach ($splits as $s) {
                if ($s->user_id) $sold[$s->user_id] = ($sold[$s->user_id] ?? 0) + $base * $s->share_percent / 100;
            }
        }
        return User::orderBy('name')->get(['id','name','monthly_sales_target'])->map(fn ($u) => [
            'id' => $u->id, 'name' => $u->name,
            'target' => (float) $u->monthly_sales_target,
            'sold' => round($sold[$u->id] ?? 0, 2),
            'has_target' => (float) $u->monthly_sales_target > 0,
            'percent' => $u->monthly_sales_target > 0 ? round(($sold[$u->id] ?? 0) / $u->monthly_sales_target * 100, 1) : 0,
        ])->values()->all();
    }
}
