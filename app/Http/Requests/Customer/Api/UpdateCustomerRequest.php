<?php

namespace App\Http\Requests\Customer\Api;

use App\Services\LoyaltyService;
use App\Support\CfdiCatalogs;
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
            'tipo_persona' => ['nullable','string','in:F,M'],
            'rfc' => ['nullable', 'string', 'max:13', 'regex:/^[A-Za-zÑñ&]{3,4}[0-9]{6}[A-Za-z0-9]{3}$/u'],
            'razon_social' => ['nullable', 'string', 'max:300'],
            'regimen_fiscal' => ['nullable', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::REGIMENES))],
            'uso_cfdi' => ['nullable', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::USOS_CFDI))],
            'codigo_postal_fiscal' => ['nullable', 'string', 'regex:/^[0-9]{5}$/'],
            'email_facturacion' => ['nullable', 'email', 'max:255'],
        ];
    }

    public function withValidator($validator): void { $validator->after(function($v){ foreach(app(\App\Services\ErpOperationsService::class)->fiscalErrors($this->all()) as $k=>$msg) $v->errors()->add($k,$msg); }); }
}
