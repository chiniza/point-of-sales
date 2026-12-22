<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponder;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Inteligencia de envíos por API: destinos que más se envían
 * (estado/municipio/colonia por tipo local/paquetería), igual que el dashboard.
 */
class DeliveryReportController extends Controller
{
    use ApiResponder;

    /** GET /api/v1/reports/delivery-destinations?from=YYYY-MM-DD&to=YYYY-MM-DD&limit=10 */
    public function destinations(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $limit = $validated['limit'] ?? 10;

        $ranking = function (string $column) use ($validated, $limit) {
            return Transaction::query()
                ->where('order_type', 'delivery')
                ->whereNotNull($column)->where($column, '!=', '')
                ->when($validated['from'] ?? null, fn ($q, $from) => $q->whereDate('created_at', '>=', $from))
                ->when($validated['to'] ?? null, fn ($q, $to) => $q->whereDate('created_at', '<=', $to))
                ->select($column.' as name', 'delivery_type', DB::raw('COUNT(*) as orders'))
                ->groupBy($column, 'delivery_type')->orderByDesc('orders')->take($limit)->get()
                ->map(fn ($r) => ['name' => $r->name, 'type' => $r->delivery_type, 'orders' => (int) $r->orders])
                ->values();
        };

        $byType = Transaction::query()
            ->where('order_type', 'delivery')
            ->when($validated['from'] ?? null, fn ($q, $from) => $q->whereDate('created_at', '>=', $from))
            ->when($validated['to'] ?? null, fn ($q, $to) => $q->whereDate('created_at', '<=', $to))
            ->select('delivery_type', DB::raw('COUNT(*) as orders'))
            ->groupBy('delivery_type')->get()
            ->map(fn ($r) => ['type' => $r->delivery_type, 'orders' => (int) $r->orders])
            ->values();

        return $this->ok([
            'from' => $validated['from'] ?? null,
            'to' => $validated['to'] ?? null,
            'by_type' => $byType,
            'estados' => $ranking('delivery_estado'),
            'municipios' => $ranking('delivery_municipio'),
            'colonias' => $ranking('delivery_colonia'),
        ]);
    }
}
