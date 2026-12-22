<?php

namespace App\Http\Requests\Customer;

use App\Services\LoyaltyService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required',
            'no_telp' => 'required|unique:customers',
            'address' => 'required',
            'is_loyalty_member' => 'nullable|boolean',
            'loyalty_tier' => ['nullable', 'string', Rule::in(array_keys(app(LoyaltyService::class)->tiers()))],
            'province_id' => 'nullable|string',
            'regency_id' => 'nullable|string',
            'district_id' => 'nullable|string',
            'village_id' => 'nullable|string',
            'rfc' => 'nullable|string|max:13',
            'razon_social' => 'nullable|string|max:300',
            'regimen_fiscal' => 'nullable|string|size:3',
            'uso_cfdi' => 'nullable|string|max:4',
            'codigo_postal_fiscal' => 'nullable|string|size:5',
            'email_facturacion' => 'nullable|email',
            'price_list_id' => 'nullable|integer|exists:price_lists,id',
        ];
    }
}
