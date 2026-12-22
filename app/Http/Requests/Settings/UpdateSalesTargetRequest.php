<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSalesTargetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'targets' => 'required|array',
            'targets.*.id' => 'required|exists:users,id',
            'targets.*.monthly_sales_target' => 'required|numeric|min:0',
        ];
    }
}
