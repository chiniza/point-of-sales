<?php

namespace App\Http\Requests\Customer\Api;

use App\Services\LoyaltyService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $customer = $this->route('customer');

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'no_telp' => ['sometimes', 'string', 'max:30', Rule::unique('customers', 'no_telp')->ignore($customer->id)],
            'address' => ['nullable', 'string'],
            'is_loyalty_member' => ['nullable', 'boolean'],
            'loyalty_tier' => ['nullable', 'string', Rule::in(array_keys(app(LoyaltyService::class)->tiers()))],
            'province_name' => ['nullable', 'string', 'max:255'],
            'regency_name' => ['nullable', 'string', 'max:255'],
            'district_name' => ['nullable', 'string', 'max:255'],
            'village_name' => ['nullable', 'string', 'max:255'],
            // Lista de precios asignada, límite de crédito y datos fiscales (CFDI).
            'price_list_id' => ['nullable', 'integer', 'exists:price_lists,id'],
            'credit_limit' => ['nullable', 'integer', 'min:0'],
            'rfc' => ['nullable', 'string', 'max:13'],
            'razon_social' => ['nullable', 'string', 'max:300'],
            'regimen_fiscal' => ['nullable', 'string', 'size:3'],
            'uso_cfdi' => ['nullable', 'string', 'max:4'],
            'codigo_postal_fiscal' => ['nullable', 'string', 'size:5'],
            'email_facturacion' => ['nullable', 'email', 'max:255'],
        ];
    }
}
