<?php
namespace App\Services;
use App\Enums\PaymentStatus;
use App\Enums\SalesReturnStatus;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
/** Metas mensuales por vendedor: avance = ventas con IVA incluido y sin envío del mes, atribuidas por reparto de comisión. La meta se compara tal cual se configura; las comisiones siguen calculándose sin IVA. */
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
        $transactions = $query->get(['id','cashier_id','salesperson_id','grand_total','shipping_cost']);
        $returns = SalesReturn::query()
            ->where('status', SalesReturnStatus::Completed)
            ->whereIn('transaction_id', $transactions->pluck('id'))
            ->get(['transaction_id', 'total_return_amount'])
            ->groupBy('transaction_id');
        $sold = [];
        foreach ($transactions as $t) {
            // Meta con IVA incluido, sin envío. Las devoluciones completadas se
            // descuentan con IVA y en la misma proporción, excluyendo el envío.
            $base = max(0, (float) $t->grand_total - (float) ($t->shipping_cost ?? 0));
            $ret = (float) ($returns->get($t->id)?->sum('total_return_amount') ?? 0);
            $retWithTax = $t->grand_total > 0 ? $base * min($ret, $t->grand_total) / $t->grand_total : 0;
            $base = max(0, $base - $retWithTax);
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
