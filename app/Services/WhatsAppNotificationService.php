<?php

namespace App\Services;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Outlet;
use App\Models\Quotation;
use App\Models\Receivable;
use App\Models\Setting;
use App\Models\Transaction;

/**
 * Mensajes transaccionales por WhatsApp (ticket, cotización, avisos),
 * siempre desde la cuenta de la sucursal donde se vendió/cotizó.
 *
 * Si esa sucursal no tiene su WhatsApp activo/vinculado, no se manda desde
 * otra sucursal ni desde la cuenta global: se reporta el motivo y no se
 * encola nada (fail-closed). La librería es no oficial (whatsapp-web.js).
 */
class WhatsAppNotificationService
{
    public function __construct(
        private readonly WhatsAppService $whatsApp,
        private readonly ?WhatsAppConsentService $consents = null,
    ) {}
    private function consentBlocked(?int $customerId, string $purpose, bool $manual): bool {
        $c = $this->consents ?? app(WhatsAppConsentService::class);
        // Revocado explícito bloquea todo; automático exige opt-in; manual = petición en mostrador.
        if (\Illuminate\Support\Facades\Schema::hasTable('whatsapp_consents')
            && \Illuminate\Support\Facades\DB::table('whatsapp_consents')->where('customer_id',$customerId)->where('purpose',$purpose)->whereNotNull('revoked_at')->exists()) return true;
        return ! $manual && ! $c->allows($customerId, $purpose);
    }

    /**
     * Encola el ticket de una venta desde su sucursal.
     *
     * @return array{queued: bool, reason: string|null, outlet: Outlet|null}
     */
    public function queueTicket(Transaction $transaction, bool $manual = false): array
    {
        $outlet = $this->whatsApp->outletForWarehouse($transaction->warehouse_id);
        $phone = WhatsAppService::normalizePhone(
            $transaction->customer?->no_telp ?? $transaction->recipient_phone
        );

        if (! $phone) {
            return $this->blocked('El cliente no tiene un teléfono válido registrado.', $outlet);
        }
        if ($this->consentBlocked($transaction->customer_id, 'transactional', $manual)) {
            return $this->blocked('Sin opt-in de WhatsApp transaccional o revocado.', $outlet);
        }
        if (! $manual && ! $this->whatsApp->accountFor($outlet)['auto_invoice']) {
            return $this->blocked('El envío automático de ticket está apagado para esta sucursal.', $outlet);
        }
        if (! $this->whatsApp->isAvailable($outlet)) {
            return $this->blocked($this->notAvailableReason($outlet), $outlet);
        }

        SendWhatsAppMessage::dispatch($phone, $this->ticketMessage($transaction, $outlet), $outlet?->id)
            ->afterCommit();

        return ['queued' => true, 'reason' => null, 'outlet' => $outlet];
    }

    /**
     * Encola la cotización desde la sucursal que la creó (su almacén).
     *
     * @return array{queued: bool, reason: string|null, outlet: Outlet|null}
     */
    public function queueQuotation(Quotation $quotation, bool $manual = false): array
    {
        $outlet = $this->whatsApp->outletForWarehouse($quotation->warehouse_id);
        $phone = WhatsAppService::normalizePhone($quotation->customer?->no_telp);

        if (! $phone) {
            return $this->blocked('El cliente de la cotización no tiene un teléfono válido registrado.', $outlet);
        }
        if ($this->consentBlocked($quotation->customer_id, 'transactional', $manual)) {
            return $this->blocked('Sin opt-in de WhatsApp transaccional o revocado.', $outlet);
        }
        if (! $manual && ! $this->whatsApp->accountFor($outlet)['auto_quotation']) {
            return $this->blocked('El envío automático de cotización está apagado para esta sucursal.', $outlet);
        }
        if (! $this->whatsApp->isAvailable($outlet)) {
            return $this->blocked($this->notAvailableReason($outlet), $outlet);
        }

        SendWhatsAppMessage::dispatch($phone, $this->quotationMessage($quotation, $outlet), $outlet?->id)
            ->afterCommit();

        if ($quotation->status === 'borrador') {
            $quotation->update(['status' => 'enviada']);
        }

        return ['queued' => true, 'reason' => null, 'outlet' => $outlet];
    }

    /**
     * Aviso/recordatorio de cuenta por cobrar desde la sucursal de la venta.
     *
     * @return array{queued: bool, reason: string|null, outlet: Outlet|null}
     */
    public function queueReceivableReminder(Receivable $receivable, bool $manual = false): array
    {
        $outlet = $this->whatsApp->outletForWarehouse($receivable->transaction?->warehouse_id);
        $phone = WhatsAppService::normalizePhone($receivable->customer?->no_telp);

        if (! $phone) {
            return $this->blocked('El cliente no tiene un teléfono válido registrado.', $outlet);
        }
        if ($this->consentBlocked($receivable->customer_id, 'collections', $manual)) {
            return $this->blocked('Sin opt-in de WhatsApp cobranza o revocado.', $outlet);
        }
        if (! $manual && ! $this->whatsApp->accountFor($outlet)['auto_reminder']) {
            return $this->blocked('Los recordatorios automáticos están apagados para esta sucursal.', $outlet);
        }
        if (! $this->whatsApp->isAvailable($outlet)) {
            return $this->blocked($this->notAvailableReason($outlet), $outlet);
        }

        SendWhatsAppMessage::dispatch($phone, $this->receivableMessage($receivable, $outlet), $outlet?->id)
            ->afterCommit();

        return ['queued' => true, 'reason' => null, 'outlet' => $outlet];
    }

    public function ticketMessage(Transaction $transaction, ?Outlet $outlet = null): string
    {
        $store = $this->storeName($outlet);
        $branch = $outlet ? " Sucursal {$outlet->name}." : '';
        $link = route('transactions.public', [
            'invoice' => $transaction->invoice,
            'token' => $transaction->ensureAccessToken(),
        ], true);

        return "Hola, gracias por tu compra en {$store}.{$branch}\n"
            ."Remisión {$transaction->invoice} por $".number_format((float) $transaction->grand_total, 2, '.', ',').".\n"
            ."Ver tu remisión: {$link}";
    }

    public function quotationMessage(Quotation $quotation, ?Outlet $outlet = null): string
    {
        $quotation->loadMissing('items');
        $store = $this->storeName($outlet);
        $branch = $outlet ? " Sucursal {$outlet->name}." : '';
        $lines = $quotation->items
            ->map(fn ($item) => "- {$item->qty} x {$item->description}: $".number_format((float) $item->line_total, 2, '.', ','))
            ->implode("\n");
        $valid = $quotation->valid_until
            ? "\nVigencia: ".$quotation->valid_until->format('d/m/Y').'.'
            : '';

        return "Hola, te compartimos tu cotización {$quotation->folio} de {$store}.{$branch}\n"
            .($lines !== '' ? $lines."\n" : '')
            .'Total: $'.number_format((float) $quotation->total, 2, '.', ',').' (IVA incluido).'
            .$valid
            ."\n¿Te la apartamos o te la enviamos a domicilio?";
    }

    public function receivableMessage(Receivable $receivable, ?Outlet $outlet = null): string
    {
        $store = $this->storeName($outlet);
        $branch = $outlet ? " Sucursal {$outlet->name}." : '';
        $due = $receivable->due_date ? ' Vence el '.$receivable->due_date->format('d/m/Y').'.' : '';

        return "Hola, te recordamos tu cuenta por cobrar {$receivable->invoice} en {$store}.{$branch} "
            .'Saldo pendiente: $'.number_format((float) $receivable->remaining, 2, '.', ',').'.'.$due
            .' Gracias.';
    }

    private function storeName(?Outlet $outlet): string
    {
        return (string) Setting::getForOutlet('store_name', $outlet, 'Tienda Médica Health Care');
    }

    private function notAvailableReason(?Outlet $outlet): string
    {
        return $outlet
            ? "La sucursal {$outlet->name} no tiene su WhatsApp activo. Configúralo en Configuración > WhatsApp eligiendo esa sucursal; no se envió desde otra cuenta."
            : 'El WhatsApp global/respaldo no está activo. Configúralo en Configuración > WhatsApp.';
    }

    /** @return array{queued: false, reason: string, outlet: Outlet|null} */
    private function blocked(string $reason, ?Outlet $outlet): array
    {
        return ['queued' => false, 'reason' => $reason, 'outlet' => $outlet];
    }
}
