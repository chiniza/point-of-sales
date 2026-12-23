<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Customer;
use App\Models\CustomerCampaign;
use App\Models\CustomerCampaignLog;
use App\Models\Outlet;
use App\Models\Receivable;
use App\Models\Setting;
use App\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class CrmAutomationService
{
    public function __construct(
        private readonly CustomerSegmentationService $segmentationService,
        private readonly ?WhatsAppService $whatsAppService = null
    ) {}

    public function audienceOptions(): array
    {
        return [
            'customer_types' => [
                ['value' => 'all', 'label' => 'Todos los clientes'],
                ['value' => 'member', 'label' => 'Miembro de lealtad'],
                ['value' => 'non_member', 'label' => 'No miembro'],
            ],
            'receivable_statuses' => [
                ['value' => 'all', 'label' => 'Todos los estatus de cuenta por cobrar'],
                ['value' => 'has_receivable', 'label' => 'Con cuenta por cobrar'],
                ['value' => 'overdue', 'label' => 'Cuentas por cobrar vencidas'],
                ['value' => 'due_soon', 'label' => 'Vence en 3 días'],
            ],
            'voucher_filters' => [
                ['value' => 'all', 'label' => 'Todos los clientes'],
                ['value' => 'has_active_voucher', 'label' => 'Con cupón activo'],
                ['value' => 'no_active_voucher', 'label' => 'Sin cupón activo'],
            ],
            'segment_options' => $this->segmentationService->segmentOptions(),
        ];
    }

    public function buildAudience(array $filters, ?CarbonInterface $at = null): Collection
    {
        $at = $at ?? now();

        $query = Customer::query()
            ->with(['segments', 'receivables', 'vouchers'])
            ->orderBy('name');

        $segmentIds = collect($filters['segment_ids'] ?? [])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($segmentIds !== []) {
            $query->whereHas('segments', fn ($builder) => $builder->whereIn('customer_segments.id', $segmentIds));
        }

        $customerType = $filters['customer_type'] ?? 'all';
        if ($customerType === 'member') {
            $query->where('is_loyalty_member', true);
        } elseif ($customerType === 'non_member') {
            $query->where('is_loyalty_member', false);
        }

        return $query->get()->filter(function (Customer $customer) use ($filters, $at) {
            $voucherFilter = $filters['voucher_filter'] ?? 'all';
            $hasActiveVoucher = $customer->vouchers
                ->filter(fn ($voucher) => $voucher->currentStatusLabel() === 'active')
                ->isNotEmpty();
            if ($voucherFilter === 'has_active_voucher' && ! $hasActiveVoucher) {
                return false;
            }
            if ($voucherFilter === 'no_active_voucher' && $hasActiveVoucher) {
                return false;
            }

            $receivableStatus = $filters['receivable_status'] ?? 'all';
            $hasOutstanding = $customer->receivables
                ->filter(fn ($receivable) => $receivable->status !== PaymentStatus::Paid && $receivable->remaining > 0)
                ->isNotEmpty();
            $hasOverdue = $customer->receivables
                ->filter(fn ($receivable) => $receivable->status !== PaymentStatus::Paid && $receivable->due_date && $at->gt($receivable->due_date))
                ->isNotEmpty();
            $hasDueSoon = $customer->receivables
                ->filter(function ($receivable) use ($at) {
                    if ($receivable->status === PaymentStatus::Paid || ! $receivable->due_date) {
                        return false;
                    }

                    return $receivable->due_date->between($at->copy()->startOfDay(), $at->copy()->addDays(3)->endOfDay());
                })
                ->isNotEmpty();

            return match ($receivableStatus) {
                'has_receivable' => $hasOutstanding,
                'overdue' => $hasOverdue,
                'due_soon' => $hasDueSoon,
                default => true,
            };
        })->values();
    }

    public function createCampaign(array $payload, int $userId): CustomerCampaign
    {
        return CustomerCampaign::query()->create([
            'name' => $payload['name'],
            'outlet_id' => $payload['outlet_id'] ?? null,
            'type' => $payload['type'],
            'status' => CustomerCampaign::STATUS_DRAFT,
            'channel' => $payload['channel'] ?? CustomerCampaign::CHANNEL_INTERNAL,
            'audience_filters' => $payload['audience_filters'] ?? [],
            'message_template' => $payload['message_template'] ?? null,
            'created_by' => $userId,
        ]);
    }

    public function updateCampaign(CustomerCampaign $campaign, array $payload): CustomerCampaign
    {
        $campaign->update([
            'name' => $payload['name'],
            'channel' => $payload['channel'] ?? CustomerCampaign::CHANNEL_INTERNAL,
            'audience_filters' => $payload['audience_filters'] ?? [],
            'message_template' => $payload['message_template'] ?? null,
        ]);

        return $campaign->fresh();
    }

    public function processCampaign(CustomerCampaign $campaign, ?CarbonInterface $at = null): CustomerCampaign
    {
        $at = $at ?? now();
        $campaign->logs()->delete();

        $audience = $this->buildAudience($campaign->audience_filters ?? [], $at);
        $snapshot = $audience->map(fn (Customer $customer) => [
            'customer_id' => $customer->id,
            'name' => $customer->name,
            'no_telp' => $customer->no_telp,
            'is_loyalty_member' => (bool) $customer->is_loyalty_member,
            'segments' => $customer->segments->pluck('name')->values()->all(),
        ])->values()->all();

        $outlet = $campaign->outlet_id ? Outlet::find($campaign->outlet_id) : null;
        // Sale del WhatsApp de la sucursal de la campaña: una sucursal sin
        // su cuenta activa no hereda la global ni la de otra sucursal.
        $waEnabled = $outlet
            ? Setting::getBoolForOutletOnly('wa_enabled', $outlet, false)
            : Setting::getBool('wa_enabled', false);
        $waAvailable = $waEnabled
            && (Setting::getForOutlet('wa_service_url', $outlet) ?: config('services.whatsapp.service_url'))
            && ($this->whatsAppService?->status($outlet)['connected'] ?? false);

        $seenPhones = [];
        foreach ($audience as $customer) {
            if ($customer->isVentaPublico()) continue;
            $phoneKey = WhatsAppService::normalizePhone($customer->no_telp);
            if ($phoneKey && isset($seenPhones[$phoneKey])) continue;
            if ($phoneKey) $seenPhones[$phoneKey] = true;
            $payload = $this->buildCustomerPayload($campaign, $customer);

            $log = $campaign->logs()->create([
                'customer_id' => $customer->id,
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'status' => CustomerCampaignLog::STATUS_READY_TO_SEND,
                'payload' => $payload,
            ]);

            if ($waAvailable && $customer->no_telp && app(WhatsAppConsentService::class)->allows($customer->id, 'promos')) {
                SendWhatsAppMessage::dispatch(
                    $customer->no_telp,
                    $payload['message'],
                    $outlet?->id,
                    $log->id,
                );
            }
        }

        $campaign->update([
            'status' => CustomerCampaign::STATUS_READY,
            'audience_snapshot' => $snapshot,
            'processed_at' => $at,
        ]);

        return $campaign->fresh(['logs.customer']);
    }

    public function cancelCampaign(CustomerCampaign $campaign): CustomerCampaign
    {
        $campaign->update(['status' => CustomerCampaign::STATUS_CANCELLED]);

        return $campaign->fresh();
    }

    public function markLog(CustomerCampaignLog $log, string $status): CustomerCampaignLog
    {
        $payload = [
            'status' => $status,
        ];

        if ($status === CustomerCampaignLog::STATUS_SENT) {
            $payload['sent_at'] = now();
        }

        $log->update($payload);
        $this->refreshCampaignStatus($log->campaign);

        return $log->fresh();
    }

    public function createInvoiceShareCampaignForTransaction(Transaction $transaction, int $userId): CustomerCampaign
    {
        $outlet = $this->whatsAppService?->outletForWarehouse($transaction->warehouse_id);
        $shareUrl = route('transactions.public', [
            'invoice' => $transaction->invoice,
            'token' => $transaction->ensureAccessToken(),
        ], true);

        $campaign = CustomerCampaign::query()->firstOrCreate(
            ['context_key' => 'invoice-share-transaction-'.$transaction->id],
            [
                'name' => 'Compartir remisión '.$transaction->invoice,
                'outlet_id' => $outlet?->id,
                'type' => CustomerCampaign::TYPE_INVOICE_SHARE,
                'status' => CustomerCampaign::STATUS_READY,
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'audience_filters' => ['transaction_id' => $transaction->id],
                'audience_snapshot' => [[
                    'customer_id' => $transaction->customer_id,
                    'transaction_id' => $transaction->id,
                    'invoice' => $transaction->invoice,
                ]],
                'message_template' => 'Remisión {{invoice}}: {{url}}',
                'processed_at' => now(),
                'created_by' => $userId,
            ]
        );

        if ($outlet && $campaign->outlet_id !== $outlet->id) {
            $campaign->update(['outlet_id' => $outlet->id]);
        }

        $campaign->logs()->updateOrCreate(
            [
                'transaction_id' => $transaction->id,
                'customer_id' => $transaction->customer_id,
            ],
            [
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'status' => CustomerCampaignLog::STATUS_READY_TO_SEND,
                'payload' => [
                    'message' => 'Remisión '.$transaction->invoice.': '.$shareUrl,
                    'whatsapp_url' => $this->whatsappLink($transaction->customer?->no_telp, 'Remisión '.$transaction->invoice.': '.$shareUrl),
                    'outlet_id' => $outlet?->id,
                    'invoice' => $transaction->invoice,
                ],
            ]
        );

        return $campaign->fresh(['logs.customer', 'logs.transaction']);
    }

    public function createInvoiceShareCampaignForReceivable(Receivable $receivable, int $userId): CustomerCampaign
    {
        $outlet = $this->whatsAppService?->outletForWarehouse($receivable->transaction?->warehouse_id);
        $campaign = CustomerCampaign::query()->firstOrCreate(
            ['context_key' => 'invoice-share-receivable-'.$receivable->id],
            [
                'name' => 'Compartir cuenta por cobrar '.$receivable->invoice,
                'outlet_id' => $outlet?->id,
                'type' => CustomerCampaign::TYPE_INVOICE_SHARE,
                'status' => CustomerCampaign::STATUS_READY,
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'audience_filters' => ['receivable_id' => $receivable->id],
                'audience_snapshot' => [[
                    'customer_id' => $receivable->customer_id,
                    'receivable_id' => $receivable->id,
                    'invoice' => $receivable->invoice,
                ]],
                'message_template' => 'Remisión {{invoice}} con saldo {{remaining}}, vence el {{due_date}}',
                'processed_at' => now(),
                'created_by' => $userId,
            ]
        );

        $shareText = sprintf(
            'Recordatorio de cuenta por cobrar %s. Saldo pendiente: $%s. Vence el: %s',
            $receivable->invoice,
            number_format($receivable->remaining, 0, '.', ','),
            optional($receivable->due_date)?->format('d/m/Y') ?? '-'
        );

        if ($outlet && $campaign->outlet_id !== $outlet->id) {
            $campaign->update(['outlet_id' => $outlet->id]);
        }

        $campaign->logs()->updateOrCreate(
            [
                'receivable_id' => $receivable->id,
                'customer_id' => $receivable->customer_id,
            ],
            [
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'status' => CustomerCampaignLog::STATUS_READY_TO_SEND,
                'payload' => [
                    'message' => $shareText,
                    'whatsapp_url' => $this->whatsappLink($receivable->customer?->no_telp, $shareText),
                    'outlet_id' => $outlet?->id,
                    'invoice' => $receivable->invoice,
                ],
            ]
        );

        return $campaign->fresh(['logs.customer', 'logs.receivable']);
    }

    public function generateScheduledReminders(?CarbonInterface $at = null): void
    {
        $at = $at ?? now();
        $this->segmentationService->syncAutoSegments($at);

        $this->generateDueSoonCampaign($at);
        $this->generateOverdueCampaign($at);
        $this->generateRepeatOrderCampaign($at);
    }

    public function reminderCampaignsQuery()
    {
        return CustomerCampaign::query()
            ->with(['creator:id,name', 'logs.customer:id,name,no_telp', 'logs.transaction:id,invoice', 'logs.receivable:id,invoice,due_date'])
            ->whereIn('type', [
                CustomerCampaign::TYPE_DUE_DATE_REMINDER,
                CustomerCampaign::TYPE_REPEAT_ORDER_REMINDER,
                CustomerCampaign::TYPE_PROMO_BROADCAST,
                CustomerCampaign::TYPE_INVOICE_SHARE,
            ])
            ->orderByDesc('processed_at')
            ->orderByDesc('created_at');
    }

    private function generateDueSoonCampaign(CarbonInterface $at): void
    {
        $receivables = Receivable::query()
            ->with(['customer:id,name,no_telp', 'transaction.warehouse:id,outlet_id'])
            ->where('status', '!=', 'paid')
            ->whereBetween('due_date', [$at->copy()->startOfDay(), $at->copy()->addDays(3)->endOfDay()])
            ->get();

        $this->generateReceivableReminderCampaigns(
            $at,
            $receivables,
            contextPrefix: 'due-soon',
            name: 'Recordatorio de vencimiento en 3 días '.$at->format('d M Y'),
            audienceFilters: ['receivable_status' => 'due_soon'],
            template: 'Recordatorio: la remisión {{invoice}} vence el {{due_date}}',
            reason: 'vencimiento próximo',
        );
    }

    private function generateOverdueCampaign(CarbonInterface $at): void
    {
        $receivables = Receivable::query()
            ->with(['customer:id,name,no_telp', 'transaction.warehouse:id,outlet_id'])
            ->where('status', '!=', 'paid')
            ->whereDate('due_date', '<', $at->toDateString())
            ->get();

        $this->generateReceivableReminderCampaigns(
            $at,
            $receivables,
            contextPrefix: 'overdue',
            name: 'Recordatorio de cuenta por cobrar vencida '.$at->format('d M Y'),
            audienceFilters: ['receivable_status' => 'overdue'],
            template: 'La cuenta por cobrar {{invoice}} está vencida desde el {{due_date}}',
            reason: 'vencida',
        );
    }

    /**
     * Una campaña de avisos por sucursal (la de la venta que originó la
     * cuenta por cobrar): cada aviso sale del WhatsApp de esa sucursal.
     * Sin sucursal (ventas viejas) queda la campaña global histórica.
     */
    private function generateReceivableReminderCampaigns(
        CarbonInterface $at,
        Collection $receivables,
        string $contextPrefix,
        string $name,
        array $audienceFilters,
        string $template,
        string $reason,
    ): void {
        $groups = $receivables->groupBy(
            fn (Receivable $receivable) => $receivable->transaction?->warehouse?->outlet_id ?? 0
        );
        if ($groups->isEmpty()) {
            $groups = collect([0 => collect()]);
        }

        foreach ($groups as $outletId => $group) {
            $outlet = $outletId ? Outlet::find($outletId) : null;
            $contextKey = $contextPrefix.'-'.$at->toDateString()
                .($outlet ? '-outlet-'.$outlet->id : '');

            $campaign = CustomerCampaign::query()->firstOrCreate(
                ['context_key' => $contextKey],
                [
                    'name' => $name.($outlet ? " — {$outlet->name}" : ''),
                    'outlet_id' => $outlet?->id,
                    'type' => CustomerCampaign::TYPE_DUE_DATE_REMINDER,
                    'status' => CustomerCampaign::STATUS_READY,
                    'channel' => CustomerCampaign::CHANNEL_INTERNAL,
                    'audience_filters' => $audienceFilters,
                    'message_template' => $template,
                    'processed_at' => $at,
                ]
            );

            if ($campaign->wasRecentlyCreated && $group->isNotEmpty()) {
                $this->fillReceivableReminderLogs($campaign, $group, $reason, $outlet);
            }
        }
    }

    private function generateRepeatOrderCampaign(CarbonInterface $at): void
    {
        $contextKey = 'repeat-order-'.$at->toDateString();
        $campaign = CustomerCampaign::query()->firstOrCreate(
            ['context_key' => $contextKey],
            [
                'name' => 'Recordatorio de recompra '.$at->format('d M Y'),
                'type' => CustomerCampaign::TYPE_REPEAT_ORDER_REMINDER,
                'status' => CustomerCampaign::STATUS_READY,
                'channel' => CustomerCampaign::CHANNEL_INTERNAL,
                'audience_filters' => ['segment_slugs' => ['inactive_customer']],
                'message_template' => 'Hace tiempo que no compras. Te invitamos a volver.',
                'processed_at' => $at,
            ]
        );

        if ($campaign->wasRecentlyCreated) {
            $customers = Customer::query()
                ->with('segments')
                ->where('loyalty_transaction_count', '>', 0)
                ->where(function ($query) use ($at) {
                    $query->whereNull('last_purchase_at')
                        ->orWhere('last_purchase_at', '<', $at->copy()->subDays(30));
                })
                ->get();

            foreach ($customers as $customer) {
                $message = 'Hola '.$customer->name.', extrañamos tu visita. Vuelve a comprar hoy.';

                $campaign->logs()->create([
                    'customer_id' => $customer->id,
                    'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                    'status' => CustomerCampaignLog::STATUS_READY_TO_SEND,
                    'payload' => [
                        'message' => $message,
                        'whatsapp_url' => $this->whatsappLink($customer->no_telp, $message),
                        'reason' => 'inactive_customer',
                    ],
                ]);
            }

            $campaign->update([
                'audience_snapshot' => $customers->map(fn (Customer $customer) => [
                    'customer_id' => $customer->id,
                    'name' => $customer->name,
                    'reason' => 'inactive_customer',
                ])->values()->all(),
            ]);
        }
    }

    private function fillReceivableReminderLogs(CustomerCampaign $campaign, Collection $receivables, string $reason, ?Outlet $outlet = null): void
    {
        // Aviso automático solo si ESA sucursal lo tiene activo y vinculado;
        // si no, queda el link manual y no sale de otra cuenta.
        $autoSend = $this->whatsAppService
            && $this->whatsAppService->accountFor($outlet)['auto_reminder']
            && $this->whatsAppService->isAvailable($outlet)
            && ($this->whatsAppService->status($outlet)['connected'] ?? false);

        foreach ($receivables as $receivable) {
            $branch = $outlet ? " Sucursal {$outlet->name}." : '';
            $message = sprintf(
                'Hola, recordatorio de %s para la remisión %s.%s Saldo pendiente: $%s. Vence el %s.',
                $reason,
                $receivable->invoice,
                $branch,
                number_format($receivable->remaining, 2, '.', ','),
                optional($receivable->due_date)?->format('d/m/Y') ?? '-'
            );

            $log = $campaign->logs()->create([
                'customer_id' => $receivable->customer_id,
                'receivable_id' => $receivable->id,
                'channel' => CustomerCampaign::CHANNEL_WHATSAPP_LINK,
                'status' => CustomerCampaignLog::STATUS_READY_TO_SEND,
                'payload' => [
                    'message' => $message,
                    'whatsapp_url' => $this->whatsappLink($receivable->customer?->no_telp, $message),
                    'reason' => $reason,
                    'invoice' => $receivable->invoice,
                    'outlet_id' => $outlet?->id,
                ],
            ]);

            if ($autoSend && $receivable->customer?->no_telp) {
                SendWhatsAppMessage::dispatch(
                    $receivable->customer->no_telp,
                    $message,
                    $outlet?->id,
                    $log->id,
                );
            }
        }

        $campaign->update([
            'audience_snapshot' => $receivables->map(fn (Receivable $receivable) => [
                'customer_id' => $receivable->customer_id,
                'receivable_id' => $receivable->id,
                'invoice' => $receivable->invoice,
                'due_date' => optional($receivable->due_date)?->toDateString(),
                'remaining' => $receivable->remaining,
            ])->values()->all(),
        ]);
    }

    private function buildCustomerPayload(CustomerCampaign $campaign, Customer $customer): array
    {
        $template = $campaign->message_template ?: 'Hola {{name}}, tenemos una promoción especial para ti.';
        $message = str_replace(
            ['{{name}}', '{{phone}}'],
            [$customer->name, $customer->no_telp],
            $template
        );

        return [
            'message' => $message,
            'whatsapp_url' => $this->whatsappLink($customer->no_telp, $message),
            'outlet_id' => $campaign->outlet_id,
            'segments' => $customer->segments->pluck('slug')->values()->all(),
        ];
    }

    /** Link manual wa.me al número del cliente (respaldo si no hay envío automático). */
    private function whatsappLink(?string $phone, string $message): string
    {
        $normalized = WhatsAppService::normalizePhone($phone);

        return 'https://wa.me/'.($normalized ?? '').'?text='.urlencode($message);
    }

    private function refreshCampaignStatus(?CustomerCampaign $campaign): void
    {
        if (! $campaign) {
            return;
        }

        $hasPending = $campaign->logs()
            ->whereIn('status', [
                CustomerCampaignLog::STATUS_PENDING,
                CustomerCampaignLog::STATUS_READY_TO_SEND,
            ])
            ->exists();

        $campaign->update([
            'status' => $hasPending
                ? CustomerCampaign::STATUS_READY
                : CustomerCampaign::STATUS_PROCESSED,
        ]);
    }
}
