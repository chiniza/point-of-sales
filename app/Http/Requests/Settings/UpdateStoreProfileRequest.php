<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdateStoreProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'store_name' => 'required|string|max:255',
            'store_address' => 'required|string|max:500',
            'store_phone' => 'nullable|string|max:50',
            'store_email' => 'nullable|email|max:255',
            'store_website' => 'nullable|string|max:255',
            'store_city' => 'nullable|string|max:255',
            'store_logo' => 'nullable|image|mimes:jpeg,jpg,png,webp,gif,svg|max:10240',
            'store_npwp' => 'nullable|string|max:20',
            'store_nib' => 'nullable|string|max:30',
            'tax_default_rate' => 'nullable|numeric|min:0|max:100',
            'brand_app_name' => 'nullable|string|max:80',
            'brand_primary_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand_accent_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand_icon' => 'nullable|image|mimes:jpeg,jpg,png,webp,gif,svg|max:10240',
            'brand_favicon' => 'nullable|image|mimes:jpeg,jpg,png,webp,gif,svg,ico|max:10240',
            'brand_login_title' => 'nullable|string|max:120',
            'brand_login_subtitle' => 'nullable|string|max:255',
            'brand_ticket_header' => 'nullable|string|max:255',
            'brand_ticket_footer' => 'nullable|string|max:255',
        ];
    }
}
