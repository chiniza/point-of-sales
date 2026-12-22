<?php

namespace App\Http\Requests\PaymentSetting;

use App\Models\PaymentSetting;
use App\Services\OutletAccessService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePaymentSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'default_gateway' => ['required', Rule::in(['cash', 'card', PaymentSetting::GATEWAY_BANK_TRANSFER, PaymentSetting::GATEWAY_MERCADO_PAGO])],
            'cash_enabled' => ['boolean'],
            'card_enabled' => ['boolean'],
            'card_terminal_provider' => ['nullable', 'string', 'max:100'],
            'card_terminal_id' => ['nullable', 'string', 'max:100'],
            'card_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'bank_transfer_enabled' => ['boolean'],
            'bank_transfer_bank' => ['nullable', 'string', 'max:100'],
            'bank_transfer_clabe' => ['nullable', 'string', 'digits:18'],
            'bank_transfer_holder' => ['nullable', 'string', 'max:150'],
            'mercado_pago_enabled' => ['boolean'],
            'mercado_pago_public_key' => ['nullable', 'string', 'max:255'],
            'mercado_pago_access_token' => ['nullable', 'string', 'max:512'],
            'mercado_pago_clear_access_token' => ['boolean'],
            'mercado_pago_mode' => ['nullable', Rule::in(['test', 'production'])],
        ];
    }

    public function messages(): array
    {
        return [
            'bank_transfer_clabe.digits' => 'La CLABE debe tener 18 dígitos.',
            'card_commission_rate.max' => 'La comisión de tarjeta no puede pasar de 100%.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $current = PaymentSetting::forOutlet(app(OutletAccessService::class)->activeOutlet($this));
            $enabled = [
                'cash' => $this->has('cash_enabled') ? $this->boolean('cash_enabled') : ($current?->isMethodEnabled('cash') ?? true),
                'card' => $this->has('card_enabled') ? $this->boolean('card_enabled') : ($current?->isMethodEnabled('card') ?? true),
                'bank_transfer' => $this->has('bank_transfer_enabled') ? $this->boolean('bank_transfer_enabled') : (bool) ($current?->bank_transfer_enabled ?? false),
                'mercado_pago' => $this->has('mercado_pago_enabled') ? $this->boolean('mercado_pago_enabled') : ($current?->isMethodEnabled('mercado_pago') ?? true),
            ];
            if (! in_array(true, $enabled, true)) {
                $validator->errors()->add('cash_enabled', 'Activa al menos un método de pago.');
            }
            $default = $this->input('default_gateway');
            if ($default && ! ($enabled[$default] ?? false)) {
                $validator->errors()->add('default_gateway', 'El método predeterminado debe estar activo.');
            }
        });
    }
}
