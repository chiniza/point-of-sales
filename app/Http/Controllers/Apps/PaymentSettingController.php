<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentSetting\UpdatePaymentSettingRequest;
use App\Models\PaymentSetting;
use App\Queries\Settings\PaymentSettingQuery;
use App\Services\AuditLogService;
use App\Support\Appearance\Appearance;
use Inertia\Inertia;

class PaymentSettingController extends Controller
{
    public function __construct(
        protected readonly AuditLogService $auditLogService,
        protected readonly PaymentSettingQuery $paymentSettingQuery
    ) {}

    public function edit()
    {
        $setting = $this->paymentSettingQuery->forActiveOutlet();

        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/Settings/Payment'), [
            'setting' => $setting->toSettingsArray(),
            'paymentSettingSources' => $setting->paymentSettingSources(),
            'supportedGateways' => [
                ['value' => 'cash', 'label' => 'Efectivo'],
                ['value' => 'card', 'label' => 'Tarjeta'],
                ['value' => PaymentSetting::GATEWAY_BANK_TRANSFER, 'label' => 'Transferencia bancaria'],
                ['value' => PaymentSetting::GATEWAY_MERCADO_PAGO, 'label' => 'Mercado Pago'],
            ],
        ]);
    }

    public function update(UpdatePaymentSettingRequest $request)
    {
        $setting = $this->paymentSettingQuery->forActiveOutlet();
        $beforeState = $setting->replicate();
        $data = $request->validated();

        $setting->applySettings($data);

        $this->auditLogService->log(
            event: 'payment.setting.updated',
            module: 'payment_settings',
            auditable: $setting,
            description: 'Configuración de métodos de pago se actualizó.',
            before: $beforeState->toAuditArray(),
            after: $setting->toAuditArray(),
        );

        return redirect()
            ->route('settings.payments.edit')
            ->with('success', 'Configuración de métodos de pago se guardó correctamente.');
    }
}
