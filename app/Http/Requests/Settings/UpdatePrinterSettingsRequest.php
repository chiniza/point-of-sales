<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePrinterSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'printer_auto_print' => ['boolean'],
            'printer_paper_size' => ['required', 'in:80mm,58mm'],
            'printer_mode' => ['required', 'in:usb,network'],
            'printer_host' => ['nullable', 'string', 'max:255', 'required_if:printer_mode,network'],
            'printer_port' => ['nullable', 'integer', 'min:1', 'max:65535', 'required_if:printer_mode,network'],
        ];
    }

    public function messages(): array
    {
        return [
            'printer_host.required_if' => 'El host de la impresora de red debe completarse en modo red.',
            'printer_port.required_if' => 'El puerto de la impresora de red debe completarse en modo red.',
        ];
    }
}
