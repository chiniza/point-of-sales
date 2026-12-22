<?php
namespace App\Services;
use App\Enums\PaymentStatus;
use App\Enums\SalesReturnStatus;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
/** Metas mensuales por vendedor: avance = ventas con IVA incluido y sin envío del mes de cobro (paid_at, fallback creación), atribuidas por reparto de comisión. La meta se compara tal cual se configura; las comisiones siguen calculándose sin IVA. */
class SellerTargetService
{
    public function progress(?Carbon $month = null, $warehouseIds = null, bool $includeLegacy = false): array
    {
        $month ??= now();
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $query = Transaction::query()->with('commissions')
            ->where('payment_status', PaymentStatus::Paid)
            ->whereRaw('COALESCE(paid_at, created_at) BETWEEN ? AND ?', [$start, $end]);
        if ($warehouseIds !== null) {
            $query->where(fn ($q) => $q->whereIn('warehouse_id', $warehouseIds)->when($includeLegacy, fn ($q2) => $q2->orWhereNull('warehouse_id')));
        }
        $columns = ['id','cashier_id','salesperson_id','grand_total','shipping_cost','delivery_shipping_cost','shipping_included_in_total','delivery_type','paid_at','created_at'];
        $transactions = $query->get($columns);
        // Devoluciones completadas dentro del mes descuentan en el mes; una
        // posterior no reescribe la meta de un mes cerrado, entra como
        // ajuste negativo en el mes en que se completó.
        $returns = SalesReturn::query()
            ->where('status', SalesReturnStatus::Completed)
            ->whereIn('transaction_id', $transactions->pluck('id'))
            ->whereRaw('COALESCE(completed_at, created_at) <= ?', [$end])
            ->get(['transaction_id', 'total_return_amount'])
            ->groupBy('transaction_id');
        $sold = [];
        $apply = function (Transaction $t, float $amount) use (&$sold) {
            $splits = $t->commissions->isNotEmpty() ? $t->commissions
                : collect([(object)['user_id' => $t->salesperson_id ?? $t->cashier_id, 'share_percent' => 100]]);
            foreach ($splits as $s) {
                if ($s->user_id) $sold[$s->user_id] = ($sold[$s->user_id] ?? 0) + $amount * $s->share_percent / 100;
            }
        };
        foreach ($transactions as $t) {
            // Meta con IVA incluido, sin envío. Las devoluciones completadas se
            // descuentan con IVA y en la misma proporción, excluyendo el envío.
            $base = max(0, (float) $t->grand_total - $t->includedShippingCost());
            $ret = (float) ($returns->get($t->id)?->sum('total_return_amount') ?? 0);
            $retWithTax = $t->grand_total > 0 ? $base * min($ret, $t->grand_total) / $t->grand_total : 0;
            $apply($t, max(0, $base - $retWithTax));
        }
        $adjustments = SalesReturn::query()
            ->where('status', SalesReturnStatus::Completed)
            ->whereRaw('COALESCE(completed_at, created_at) BETWEEN ? AND ?', [$start, $end])
            ->whereHas('transaction', function ($q) use ($warehouseIds, $includeLegacy, $start) {
                $q->where('payment_status', PaymentStatus::Paid)
                    ->whereRaw('COALESCE(paid_at, created_at) < ?', [$start]);
                if ($warehouseIds !== null) {
                    $q->where(fn ($q2) => $q2->whereIn('warehouse_id', $warehouseIds)->when($includeLegacy, fn ($q3) => $q3->orWhereNull('warehouse_id')));
                }
            })
            ->with(['transaction' => fn ($q) => $q->select([...$columns, 'warehouse_id'])->with('commissions')])
            ->get(['id', 'transaction_id', 'total_return_amount', 'completed_at', 'created_at'])
            ->groupBy('transaction_id');
        foreach ($adjustments as $transactionId => $group) {
            $t = $group->first()->transaction;
            if (! $t) continue;
            $base = max(0, (float) $t->grand_total - $t->includedShippingCost());
            $prior = (float) SalesReturn::query()
                ->where('status', SalesReturnStatus::Completed)
                ->where('transaction_id', $transactionId)
                ->whereRaw('COALESCE(completed_at, created_at) < ?', [$start])
                ->sum('total_return_amount');
            $current = (float) $group->sum('total_return_amount');
            $retWithTax = $t->grand_total > 0
                ? $base * (min($prior + $current, $t->grand_total) - min($prior, $t->grand_total)) / $t->grand_total
                : 0;
            if ($retWithTax > 0) $apply($t, -$retWithTax);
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
