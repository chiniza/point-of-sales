<?php

namespace App\Http\Requests\Product\Api;

use App\Http\Requests\Product\Concerns\SyncsPrimaryPriceListPrice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    use SyncsPrimaryPriceListPrice;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $product = $this->route('product');

        return [
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'barcode' => ['sometimes', 'string', 'max:255', Rule::unique('products', 'barcode')->ignore($product->id)],
            'sku' => ['nullable', 'string', 'max:255', Rule::unique('products', 'sku')->ignore($product->id)],
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'supplier_id' => ['sometimes', 'nullable', 'integer', 'exists:suppliers,id'],
            'brand_id' => ['sometimes', 'nullable', 'integer', 'exists:brands,id'],
            'brand_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'buy_price' => ['sometimes', 'numeric', 'min:0'],
            'sell_price' => ['sometimes', 'numeric', 'min:0'],
            'stock' => ['nullable', 'integer', 'min:0'],
            'min_stock' => ['nullable', 'integer', 'min:0'],
            'max_stock' => ['nullable', 'integer', 'min:0'],
            'tax_type' => ['nullable', 'in:exclusive,inclusive'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'image' => ['nullable', 'string', 'max:255'],
            'is_composite' => ['nullable', 'boolean'],
            // Campos SAT (CFDI 4.0), misma validación que el formulario web.
            'sat_clave_prod_serv' => ['nullable', 'string', 'regex:/^\d{8}$/'],
            'sat_clave_unidad' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{2,3}$/'],
            'sat_objeto_imp' => ['nullable', 'in:01,02,03,04'],
            // Precios por lista: mapa {price_list_id: precio|null} (null borra el renglón).
            'price_list_prices' => ['nullable', 'array'],
            'price_list_prices.*' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
