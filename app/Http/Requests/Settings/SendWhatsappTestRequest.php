<?php

namespace App\Http\Requests\Settings;

use App\Services\WhatsAppService;
use Illuminate\Foundation\Http\FormRequest;

class SendWhatsappTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'outlet_id' => ['nullable', 'integer', 'exists:outlets,id'],
            'target' => ['required', 'string', 'max:20', function ($attribute, $value, $fail) {
                if (! WhatsAppService::normalizePhone($value)) {
                    $fail('Escribe un número destino válido de 10 dígitos.');
                }
            }],
        ];
    }
}
