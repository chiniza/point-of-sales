<?php

namespace App\Http\Requests\Settings;

use App\Services\WhatsAppService;
use Illuminate\Foundation\Http\FormRequest;

class UpdateWhatsappSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Sucursal a configurar; null = cuenta global/respaldo (sin sucursales).
            'outlet_id' => ['nullable', 'integer', 'exists:outlets,id'],
            'wa_service_url' => ['nullable', 'url', 'max:255'],
            'wa_phone' => ['nullable', 'string', 'max:20', function ($attribute, $value, $fail) {
                if ($value && ! WhatsAppService::normalizePhone($value)) {
                    $fail('Escribe el número de WhatsApp de la sucursal con 10 dígitos.');
                }
            }],
            'wa_enabled' => ['boolean'],
            'wa_auto_reminder' => ['boolean'],
            'wa_auto_invoice' => ['boolean'],
            'wa_auto_quotation' => ['boolean'],
        ];
    }
}
