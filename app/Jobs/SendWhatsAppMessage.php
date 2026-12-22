<?php

namespace App\Jobs;

use App\Models\CustomerCampaignLog;
use App\Models\Outlet;
use App\Services\CrmAutomationService;
use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        public readonly string $target,
        public readonly string $message,
        public readonly ?int $outletId = null,
        public readonly ?int $campaignLogId = null,
    ) {}

    public function handle(WhatsAppService $whatsAppService, CrmAutomationService $crmAutomationService): void
    {
        // Sale de la cuenta de ESTA sucursal; sin outletId, de la global/respaldo.
        $outlet = $this->outletId ? Outlet::find($this->outletId) : null;

        if ($this->outletId && ! $outlet) {
            return; // La sucursal ya no existe: no enviar desde otra cuenta.
        }

        if (! $whatsAppService->isAvailable($outlet)) {
            return; // WhatsApp de esa sucursal apagado/sin configurar: no reintentar.
        }

        if (! $whatsAppService->send($this->target, $this->message, $outlet)) {
            // Sesión reconectando o gateway caído: que la cola reintente
            // (tries/backoff) en vez de perder el mensaje en silencio.
            throw new \RuntimeException(
                'No se pudo enviar por WhatsApp desde '.($outlet?->name ?? 'la cuenta global').'; se reintentará.'
            );
        }

        if ($this->campaignLogId) {
            $log = CustomerCampaignLog::find($this->campaignLogId);

            if ($log) {
                $crmAutomationService->markLog($log, CustomerCampaignLog::STATUS_SENT);
            }
        }
    }
}
