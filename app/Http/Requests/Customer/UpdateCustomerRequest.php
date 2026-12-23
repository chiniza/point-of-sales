<?php

namespace App\Http\Requests\Customer;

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
            'name' => 'required',
            'no_telp' => 'required|unique:customers,no_telp,'.$customer->id,
            'address' => 'required',
            'is_loyalty_member' => 'nullable|boolean',
            'loyalty_tier' => ['nullable', 'string', Rule::in(array_keys(app(LoyaltyService::class)->tiers()))],
            'province_id' => 'nullable|string',
            'regency_id' => 'nullable|string',
            'district_id' => 'nullable|string',
            'village_id' => 'nullable|string',
            'rfc' => ['nullable', 'string', 'max:13', 'regex:/^[A-Za-zÑñ&]{3,4}[0-9]{6}[A-Za-z0-9]{3}$/u'],
            'razon_social' => 'nullable|string|max:300',
            'regimen_fiscal' => ['nullable', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::REGIMENES))],
            'uso_cfdi' => ['nullable', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::USOS_CFDI))],
            'codigo_postal_fiscal' => ['nullable', 'string', 'regex:/^[0-9]{5}$/'],
            'email_facturacion' => 'nullable|email',
            'price_list_id' => 'nullable|integer|exists:price_lists,id',
            // Vacío/0 = sin crédito (el checkout lo bloquea), no ilimitado.
            'credit_limit' => 'nullable|integer|min:0',
        ];
    }
}
