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
        // El editor de formato guarda solo ticket_format (+ sucursal/caja);
        // el formulario clásico de impresora sigue exigiendo papel/modo.
        return [
            'outlet_id' => ['nullable', 'integer'],
            'caja' => ['nullable', 'string', 'max:60'],
            'printer_auto_print' => ['boolean'],
            'printer_paper_size' => ['required_without:ticket_format', 'in:80mm,58mm'],
            'printer_mode' => ['required_without:ticket_format', 'in:usb,network'],
            'printer_host' => ['nullable', 'string', 'max:255', 'required_if:printer_mode,network'],
            'printer_port' => ['nullable', 'integer', 'min:1', 'max:65535', 'required_if:printer_mode,network'],
            'ticket_format' => ['nullable', 'array'],
            'ticket_format.paper_size' => ['required_with:ticket_format', 'in:80mm,58mm'],
            'ticket_format.chars_per_line' => ['nullable', 'integer', 'min:0', 'max:64'],
            'ticket_format.header_text' => ['nullable', 'string', 'max:500'],
            'ticket_format.footer_text' => ['nullable', 'string', 'max:500'],
            'ticket_format.open_drawer' => ['nullable', 'in:cash,always,never'],
            'ticket_format.show_logo' => ['nullable', 'boolean'],
            'ticket_format.show_customer' => ['nullable', 'boolean'],
            'ticket_format.show_seller' => ['nullable', 'boolean'],
            'ticket_format.show_branch' => ['nullable', 'boolean'],
            'ticket_format.show_tax' => ['nullable', 'boolean'],
            'ticket_format.show_shipping' => ['nullable', 'boolean'],
            'ticket_format.show_delivery' => ['nullable', 'boolean'],
            'ticket_format.show_rental' => ['nullable', 'boolean'],
            'ticket_format.auto_cut' => ['nullable', 'boolean'],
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
