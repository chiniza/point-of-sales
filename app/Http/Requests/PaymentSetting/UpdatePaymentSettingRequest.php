<?php

namespace App\Http\Requests\PaymentSetting;

use App\Models\PaymentSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePaymentSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'default_gateway' => [
                'required',
                Rule::in(['cash', 'card', PaymentSetting::GATEWAY_BANK_TRANSFER, 'mercado_pago']),
            ],
            'bank_transfer_enabled' => ['boolean'],
        ];
    }
}
