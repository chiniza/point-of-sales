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
            'setting' => $setting->toSettingsArray(),
            'supported_gateways' => [
                ['value' => 'cash', 'label' => 'Efectivo'],
                ['value' => 'card', 'label' => 'Tarjeta'],
                ['value' => PaymentSetting::GATEWAY_BANK_TRANSFER, 'label' => 'Transferencia bancaria'],
                ['value' => PaymentSetting::GATEWAY_MERCADO_PAGO, 'label' => 'Mercado Pago'],
            ],
        ]);
    }

    /** PUT /api/v1/settings/payments */
    public function updatePaymentSettings(UpdatePaymentSettingRequest $request): JsonResponse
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

        return $this->ok(['setting' => $setting->toSettingsArray()]);
    }
}
