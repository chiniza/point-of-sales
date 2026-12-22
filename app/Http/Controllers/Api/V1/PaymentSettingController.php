<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentSetting\UpdatePaymentSettingRequest;
use App\Http\Traits\ApiResponder;
use App\Models\PaymentSetting;
use App\Queries\Settings\PaymentSettingQuery;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;

class PaymentSettingController extends Controller
{
    use ApiResponder;

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly PaymentSettingQuery $paymentSettingQuery,
    ) {}

    /** GET /api/v1/settings/payments */
    public function editPaymentSettings(): JsonResponse
    {
        $setting = $this->paymentSettingQuery->forActiveOutlet();

        return $this->ok([
            'setting' => [
                'default_gateway' => $setting->default_gateway,
                'bank_transfer_enabled' => (bool) $setting->bank_transfer_enabled,
            ],
            'supported_gateways' => [
                ['value' => 'cash', 'label' => 'Efectivo'],
                ['value' => 'card', 'label' => 'Tarjeta'],
                ['value' => PaymentSetting::GATEWAY_BANK_TRANSFER, 'label' => 'Transferencia bancaria'],
                ['value' => 'mercado_pago', 'label' => 'Mercado Pago'],
            ],
        ]);
    }

    /** PUT /api/v1/settings/payments */
    public function updatePaymentSettings(UpdatePaymentSettingRequest $request): JsonResponse
    {
        $setting = $this->paymentSettingQuery->forActiveOutlet();
        $beforeState = $setting->replicate();
        $data = $request->validated();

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
            before: ['default_gateway' => $beforeState->default_gateway, 'bank_transfer_enabled' => (bool) $beforeState->bank_transfer_enabled],
            after: ['default_gateway' => $setting->default_gateway, 'bank_transfer_enabled' => (bool) $setting->bank_transfer_enabled],
        );

        return $this->ok(['setting' => [
            'default_gateway' => $setting->default_gateway,
            'bank_transfer_enabled' => (bool) $setting->bank_transfer_enabled,
        ]]);
    }
}
