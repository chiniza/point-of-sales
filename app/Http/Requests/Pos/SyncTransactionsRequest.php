<?php

namespace App\Http\Requests\Pos;

use Illuminate\Foundation\Http\FormRequest;

class SyncTransactionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // NOTE: delivery fields are declared here so validated() keeps them
        // (P0-2: they used to be discarded and every offline delivery sale
        // failed checkout validation forever). Requiredness for delivery
        // (recipient/address when delivery intel is on) is enforced per
        // transaction by CheckoutRequest inside the sync checkout, so one
        // incomplete record fails alone instead of 422-ing the whole batch.
        return [
            // Safe batch size; the frontend flush chunks larger queues.
            'transactions' => ['required', 'array', 'max:50'],
            'transactions.*.client_uuid' => ['required', 'uuid'],
            'transactions.*.customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'transactions.*.customer_voucher_id' => ['nullable', 'integer', 'exists:customer_vouchers,id'],
            'transactions.*.salesperson_id' => ['nullable', 'integer', 'exists:users,id'],
            // Branch/shift/date of the offline sale, when the client knows
            // them. SyncController preserves them (or rejects the record
            // instead of booking it into the sync-time branch/shift).
            'transactions.*.warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'transactions.*.cashier_shift_id' => ['nullable', 'integer', 'exists:cashier_shifts,id'],
            'transactions.*.sold_at' => ['nullable', 'date'],
            // Total actually charged offline; used only to detect a
            // server-price mismatch for tenders/non-cash payments, never
            // as the booked total (server pricing wins).
            'transactions.*.grand_total' => ['nullable', 'integer', 'min:0'],
            'transactions.*.discount' => ['nullable', 'integer', 'min:0'],
            // Sin required aquí: un registro sin motivo falla solo en
            // su checkout interno, no tumba todo el lote de sync.
            'transactions.*.discount_reason' => ['nullable', 'string', 'min:3', 'max:255'],
            'transactions.*.shipping_cost' => ['nullable', 'integer', 'min:0'],
            'transactions.*.courier' => ['nullable', 'string', 'max:100'],
            'transactions.*.delivery_type' => ['nullable', 'in:local,parcel'],
            'transactions.*.recipient_name' => ['nullable', 'string', 'max:150'],
            'transactions.*.recipient_phone' => ['nullable', 'string', 'max:30'],
            'transactions.*.delivery_street' => ['nullable', 'string', 'max:255'],
            'transactions.*.delivery_colonia' => ['nullable', 'string', 'max:150'],
            'transactions.*.delivery_municipio' => ['nullable', 'string', 'max:150'],
            'transactions.*.delivery_estado' => ['nullable', 'string', 'max:100'],
            'transactions.*.delivery_cp' => ['nullable', 'string', 'max:10'],
            'transactions.*.tracking_number' => ['nullable', 'string', 'max:100'],
            'transactions.*.redeem_points' => ['nullable', 'integer', 'min:0'],
            'transactions.*.cash' => ['nullable', 'numeric', 'min:0'],
            'transactions.*.payment_method' => ['nullable', 'in:cash,card,pay_later,bank_transfer,mercado_pago,split'],
            'transactions.*.tenders' => ['nullable', 'array', 'max:2'],
            'transactions.*.tenders.*.method' => ['required', 'string', 'in:cash,card,bank_transfer,mercado_pago'],
            'transactions.*.tenders.*.amount' => ['required', 'integer', 'min:1'],
            'transactions.*.tenders.*.cash_received' => ['nullable', 'integer', 'min:0'],
            'transactions.*.tenders.*.bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'transactions.*.tenders.*.payment_reference' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\/-]{3,100}$/'],
            'transactions.*.payment_reference' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\/-]{3,100}$/'],
            'transactions.*.bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'transactions.*.pay_later' => ['nullable', 'boolean'],
            'transactions.*.due_date' => ['nullable', 'date'],
            'transactions.*.order_type' => ['nullable', 'in:in_store,takeaway,delivery'],
            'transactions.*.note' => ['nullable', 'string', 'max:1000'],
            'transactions.*.items' => ['required', 'array', 'min:1'],
            'transactions.*.items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'transactions.*.items.*.qty' => ['required', 'numeric', 'min:0.01'],
            'transactions.*.items.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
        ];
    }
}
