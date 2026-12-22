<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponder;
use App\Models\Transaction;
use App\Services\CommissionReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Comisiones por API: reporte quincenal por vendedor, tasas por vendedor
 * y reparto/ajuste por venta. Misma lógica que el dashboard.
 */
class CommissionReportController extends Controller
{
    use ApiResponder;

    public function __construct(private readonly CommissionReportService $commissions) {}

    /**
     * GET /api/v1/reports/commissions?period=YYYY-MM-DD&seller_id=
     * period = fecha de inicio de la quincena (1 o 16); sin period, la actual.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'period' => ['nullable', 'date'],
            'seller_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        return $this->ok($this->commissions->report(
            $request->input('period'),
            $request->integer('seller_id') ?: null,
        ));
    }

    /** PUT /api/v1/reports/commissions/rates — % de comisión por vendedor. */
    public function updateRates(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rates' => ['required', 'array'],
            'rates.*.id' => ['required', 'exists:users,id'],
            'rates.*.commission_rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
        $this->commissions->updateRates($data['rates']);

        return $this->ok($this->commissions->report()['sellers'], __('messages.commissions.rates_saved'));
    }

    /** POST /api/v1/reports/commissions/transactions/{transaction} — reparto = 100%. */
    public function updateSale(Request $request, Transaction $transaction): JsonResponse
    {
        $data = $request->validate([
            'splits' => ['required', 'array', 'min:1'],
            'splits.*.user_id' => ['required', 'distinct', 'exists:users,id'],
            'splits.*.share_percent' => ['required', 'numeric', 'min:0.01', 'max:100'],
            'splits.*.commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'is_shared' => ['nullable', 'boolean'],
        ]);
        $transaction = $this->commissions->updateSale($transaction, $data['splits'], $data['is_shared'] ?? null);

        return $this->ok([
            'transaction_id' => $transaction->id,
            'invoice' => $transaction->invoice,
            'salesperson_id' => $transaction->salesperson_id,
            'commission_rate' => $transaction->commission_rate !== null ? (float) $transaction->commission_rate : null,
            'commission_is_shared' => (bool) $transaction->commission_is_shared,
            'price_list_id' => $transaction->price_list_id,
            'splits' => $transaction->commissions->map(fn ($c) => [
                'user_id' => $c->user_id,
                'name' => $c->user?->name,
                'share_percent' => (float) $c->share_percent,
                'commission_rate' => (float) $c->commission_rate,
                'commission_amount' => (float) $c->commission_amount,
            ])->values(),
        ], __('messages.commissions.sale_saved'));
    }
}
