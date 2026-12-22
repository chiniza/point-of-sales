<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCourierSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'courier_name' => ['nullable', 'string', 'max:100'],
            'courier_default_fee' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'courier_name.max' => 'El nombre del mensajero puede tener máximo 100 caracteres.',
            'courier_default_fee.min' => 'El costo de envío predeterminado no puede ser negativo.',
        ];
    }
}
