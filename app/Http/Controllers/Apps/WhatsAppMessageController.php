<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Quotation;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Services\OutletAccessService;
use App\Services\WhatsAppNotificationService;
use Illuminate\Http\Request;

/**
 * Envío manual por WhatsApp desde la sucursal donde se vendió/cotizó.
 * Si esa sucursal no tiene su cuenta activa, se avisa y no se manda
 * desde otra sucursal ni desde la cuenta global.
 */
class WhatsAppMessageController extends Controller
{
    public function __construct(
        private readonly WhatsAppNotificationService $notifications,
        private readonly OutletAccessService $outletAccess,
    ) {}

    public function ticket(Request $request, Transaction $transaction)
    {
        abort_unless($this->outletAccess->canUseWarehouse($request->user(), $transaction->warehouse), 404);

        $result = $this->notifications->queueTicket($transaction, manual: true);

        return $this->respond($result, 'Ticket encolado para enviarse por el WhatsApp de la sucursal');
    }

    public function quotation(Request $request, Quotation $quotation)
    {
        // Cotizaciones viejas sin almacén: se asignan a la sucursal activa
        // para que quede registrado desde qué sucursal salió.
        if (! $quotation->warehouse_id) {
            $warehouse = $this->outletAccess->activeOutlet($request)?->warehouses()
                ->where('is_active', true)->orderBy('sort_order')->orderBy('id')->first();
            if ($warehouse) {
                $quotation->update(['warehouse_id' => $warehouse->id]);
            }
        }

        abort_unless($this->outletAccess->canUseWarehouse($request->user(), $quotation->warehouse), 404);

        $result = $this->notifications->queueQuotation($quotation, manual: true);

        return $this->respond($result, 'Cotización encolada para enviarse por el WhatsApp de la sucursal');
    }

    public function receivable(Request $request, Receivable $receivable)
    {
        abort_unless(
            $this->outletAccess->canUseWarehouse($request->user(), $receivable->transaction?->warehouse),
            404
        );

        $result = $this->notifications->queueReceivableReminder($receivable, manual: true);

        return $this->respond($result, 'Aviso encolado para enviarse por el WhatsApp de la sucursal');
    }

    /** @param array{queued: bool, reason: string|null, outlet: mixed} $result */
    private function respond(array $result, string $successPrefix)
    {
        if (! $result['queued']) {
            return back()->with('error', $result['reason']);
        }

        $branch = $result['outlet'] ? " {$result['outlet']->name}" : ' global/respaldo';

        return back()->with('success', $successPrefix.$branch.'.');
    }
}
