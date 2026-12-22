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
            'setting' => [
                'default_gateway' => $setting->default_gateway,
                'bank_transfer_enabled' => (bool) $setting->bank_transfer_enabled,
            ],
            'supportedGateways' => [
                ['value' => 'cash', 'label' => 'Efectivo'],
                ['value' => 'card', 'label' => 'Tarjeta'],
                ['value' => PaymentSetting::GATEWAY_BANK_TRANSFER, 'label' => 'Transferencia bancaria'],
                ['value' => 'mercado_pago', 'label' => 'Mercado Pago'],
            ],
        ]);
    }

    public function update(UpdatePaymentSettingRequest $request)
    {
        $setting = $this->paymentSettingQuery->forActiveOutlet();
        $beforeState = $setting->replicate();
        $data = $request->validated();

        // Pasarelas indonesias retiradas: quedan apagadas aunque hubiera credenciales guardadas.
        $setting->update([
            'default_gateway' => $data['default_gateway'],
            'bank_transfer_enabled' => (bool) ($data['bank_transfer_enabled'] ?? false),
            'midtrans_enabled' => false,
            'xendit_enabled' => false,
        ]);

        $this->auditLogService->log(
            event: 'payment.setting.updated',
            module: 'payment_settings',
            auditable: $setting,
            description: 'Configuración de métodos de pago se actualizó.',
            before: [
                'default_gateway' => $beforeState->default_gateway,
                'bank_transfer_enabled' => (bool) $beforeState->bank_transfer_enabled,
            ],
            after: [
                'default_gateway' => $setting->default_gateway,
                'bank_transfer_enabled' => (bool) $setting->bank_transfer_enabled,
            ],
        );

        return redirect()
            ->route('settings.payments.edit')
            ->with('success', 'Configuración de métodos de pago se guardó correctamente.');
    }
}
