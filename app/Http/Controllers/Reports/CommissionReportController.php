<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Services\CommissionReportService;
use App\Support\Appearance\Appearance;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CommissionReportController extends Controller
{
    public function __construct(private readonly CommissionReportService $commissions) {}

    /** Quincenas TMHC: 1-15 paga el 22; 16-fin de mes paga el 7 del siguiente. */
    public static function periodFor(Carbon $date): array
    {
        return CommissionReportService::periodFor($date);
    }

    public static function periods(): array
    {
        return CommissionReportService::periods();
    }

    public function index(Request $request)
    {
        return Inertia::render(
            Appearance::page($request->user(), 'Dashboard/Reports/Commissions'),
            $this->commissions->report($request->input('period'), $request->integer('seller_id') ?: null),
        );
    }

    public function updateRates(Request $request)
    {
        $data = $request->validate([
            'rates' => ['required', 'array'],
            'rates.*.id' => ['required', 'exists:users,id'],
            'rates.*.commission_rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
        $this->commissions->updateRates($data['rates']);

        return back()->with('success', __('messages.commissions.rates_saved'));
    }

    /** Ajuste por venta (ej. mayoreo menor %) y reparto entre vendedores = 100%. */
    public function updateSale(Request $request, Transaction $transaction)
    {
        $data = $request->validate([
            'splits' => ['required', 'array', 'min:1'],
            'splits.*.user_id' => ['required', 'distinct', 'exists:users,id'],
            'splits.*.share_percent' => ['required', 'numeric', 'min:0.01', 'max:100'],
            'splits.*.commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'is_shared' => ['nullable', 'boolean'],
        ]);
        $this->commissions->updateSale($transaction, $data['splits'], $data['is_shared'] ?? null);

        return back()->with('success', __('messages.commissions.sale_saved'));
    }
}
