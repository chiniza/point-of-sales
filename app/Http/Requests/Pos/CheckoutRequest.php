<?php

namespace App\Http\Requests\Pos;

use App\Rules\ValidSalesperson;
use Illuminate\Foundation\Http\FormRequest;

class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // El descuento no viaja por query string (P0-3): solo cuenta
        // el del cuerpo del POST, y en ventas de cotización el
        // CheckoutService lo reemplaza por el de la cotización.
        if ($this->query->has('discount') && ! $this->getInputSource()->has('discount')) {
            $this->merge(['discount' => null]);
        }
    }

    public function rules(): array
    {
        $intel = (bool) config('features.delivery_intel');
        return [
            'customer_id' => [
                'nullable',
                'integer',
                'exists:customers,id',
                'required_if:payment_method,pay_later',
            ],
            'customer_voucher_id' => ['nullable', 'integer', 'exists:customer_vouchers,id'],
            'salesperson_id' => ['nullable', 'integer', 'exists:users,id', new ValidSalesperson],
            'discount' => ['nullable', 'integer', 'min:0'],
            // Motivo del descuento manual: lo exige CheckoutService
            // si discount > 0 (en cotización vale su nota/folio, por
            // eso aquí no es required_if).
            'discount_reason' => ['nullable', 'string', 'min:3', 'max:255'],
            'shipping_cost' => ['nullable', 'integer', 'min:0'],
            'courier' => ['nullable', 'string', 'max:100'],
            'delivery_type' => ['nullable', 'in:local,parcel', $intel ? 'required_if:order_type,delivery' : 'nullable'],
            'recipient_name' => ['nullable', 'string', 'max:150', $intel ? 'required_if:order_type,delivery' : 'nullable'],
            'recipient_phone' => ['nullable', 'string', 'max:30', $intel ? 'required_if:order_type,delivery' : 'nullable'],
            'delivery_street' => ['nullable', 'string', 'max:255', $intel ? 'required_if:order_type,delivery' : 'nullable'],
            'delivery_colonia' => ['nullable', 'string', 'max:150', $intel ? 'required_if:order_type,delivery' : 'nullable'],
            'delivery_municipio' => ['nullable', 'string', 'max:150', $intel ? 'required_if:order_type,delivery' : 'nullable'],
            'delivery_estado' => ['nullable', 'string', 'max:100', $intel ? 'required_if:delivery_type,parcel' : 'nullable'],
            'delivery_cp' => ['nullable', 'string', 'max:10', $intel ? 'required_if:delivery_type,parcel' : 'nullable'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'redeem_points' => ['nullable', 'integer', 'min:0'],
            'cash' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'in:cash,card,bank_transfer,mercado_pago,pay_later,split'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'payment_reference' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\/-]{3,100}$/'],
            'due_date' => ['nullable', 'date', 'required_if:payment_method,pay_later'],
            'customer_npwp' => ['nullable', 'string', 'max:50'],
            'order_type' => ['nullable', 'in:in_store,takeaway,delivery'],
            'note' => ['nullable', 'string', 'max:1000'],
            'tenders' => ['nullable', 'array', 'max:2'],
            'tenders.*.method' => ['required', 'string', 'in:cash,card,bank_transfer,mercado_pago'],
            'tenders.*.amount' => ['required', 'integer', 'min:1'],
            'tenders.*.cash_received' => ['nullable', 'integer', 'min:0'],
            'tenders.*.bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'tenders.*.payment_reference' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\/-]{3,100}$/'],
            'client_uuid' => ['nullable', 'uuid'],
            'sync_fingerprint' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function messages(): array
    {
        return [
            'discount_reason.min' => 'El motivo del descuento es demasiado corto.',
        ];
    }
}
