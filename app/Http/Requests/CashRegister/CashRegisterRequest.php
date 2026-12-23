<?php

namespace App\Http\Requests\CashRegister;

use App\Models\CashRegister;
use App\Models\Warehouse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Alta/edición de caja (web y API comparten reglas). En edición todos
 * los campos son opcionales salvo los que se manden; el código es único
 * por sucursal (warehouse).
 */
class CashRegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('paper_size')) {
            // Acepta 58|80 y también '58mm'|'80mm' como el resto del sistema.
            $merge['paper_size'] = (int) preg_replace('/\D/', '', (string) $this->input('paper_size'));
        }
        if ($this->has('code') && is_string($this->input('code'))) {
            $merge['code'] = strtoupper(trim($this->input('code')));
        }
        if ($this->has('is_active')) {
            $merge['is_active'] = filter_var($this->input('is_active'), FILTER_VALIDATE_BOOL);
        }

        $this->merge($merge);
    }

    public function rules(): array
    {
        $register = $this->route('cashRegister');
        $isUpdate = $register instanceof CashRegister;
        $warehouseId = $this->input('warehouse_id') ?? ($isUpdate ? $register->warehouse_id : null);
        if (! $warehouseId && $this->input('outlet_id')) {
            // Alta solo con outlet: la caja cae en su almacén de venta.
            $warehouseId = Warehouse::where('outlet_id', $this->input('outlet_id'))
                ->active()->orderBy('sort_order')->orderBy('code')->value('id');
        }

        return [
            'warehouse_id' => [$isUpdate ? 'sometimes' : 'required_without:outlet_id', 'nullable', 'integer', 'exists:warehouses,id'],
            'outlet_id' => ['sometimes', 'nullable', 'integer', 'exists:outlets,id'],
            'name' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:100'],
            'code' => [
                $isUpdate ? 'sometimes' : 'required',
                'string', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9\-_]*$/',
                Rule::unique('cash_registers', 'code')
                    ->where('warehouse_id', $warehouseId)
                    ->ignore($isUpdate ? $register->id : null),
            ],
            'paper_size' => ['sometimes', 'integer', Rule::in(CashRegister::PAPER_SIZES)],
            'printer_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'printer_mode' => ['sometimes', 'nullable', Rule::in(CashRegister::PRINTER_MODES)],
            'printer_host' => ['sometimes', 'nullable', 'string', 'max:255', 'required_if:printer_mode,network'],
            'printer_port' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            // Serie de venta propia de la caja (opcional en el mismo payload).
            'series_prefix' => ['sometimes', 'nullable', 'string', 'max:30'],
            'series_next_number' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.unique' => 'Ya existe una caja con ese código en esta sucursal.',
            'code.regex' => 'El código solo admite letras, números, guion y guion bajo.',
            'paper_size.in' => 'El papel debe ser 58 u 80 mm.',
            'printer_host.required_if' => 'La impresora de red necesita host/IP.',
        ];
    }
}
