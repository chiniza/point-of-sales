<?php

namespace App\Http\Requests\Settings;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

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
            'store_logo' => ['nullable', 'image:allow_svg', 'mimes:jpeg,jpg,png,webp,gif,svg', 'max:10240', $this->safeSvgRule()],
            'store_npwp' => 'nullable|string|max:20',
            'store_nib' => 'nullable|string|max:30',
            'tax_default_rate' => 'nullable|numeric|min:0|max:100',
            'brand_app_name' => 'nullable|string|max:80',
            'brand_primary_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand_accent_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand_icon' => ['nullable', 'image:allow_svg', 'mimes:jpeg,jpg,png,webp,gif,svg', 'max:10240', $this->safeSvgRule()],
            'brand_favicon' => ['nullable', 'mimes:jpeg,jpg,png,webp,gif,svg,ico', 'max:10240', $this->safeSvgRule()],
            'brand_login_title' => 'nullable|string|max:120',
            'brand_login_subtitle' => 'nullable|string|max:255',
            'brand_ticket_header' => 'nullable|string|max:255',
            'brand_ticket_footer' => 'nullable|string|max:255',
        ];
    }

    /**
     * El SVG se guarda tal cual en el disco público: uno con script,
     * handlers on*, foreignObject, referencias externas o entidades XML
     * es XSS almacenado (P0-6). Se rechaza el SVG inseguro en vez de
     * sanitizarlo; el logo vectorial limpio sigue pasando. Se revisa el
     * contenido, no la extensión, para que renombrarlo a .png no lo cuele.
     */
    private function safeSvgRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! $value instanceof UploadedFile) {
                return;
            }

            $contents = (string) @file_get_contents($value->getRealPath());
            $isSvg = strtolower($value->getClientOriginalExtension()) === 'svg'
                || str_contains(strtolower((string) $value->getMimeType()), 'svg')
                || preg_match('/<svg[\s>]/i', $contents) === 1;

            if (! $isSvg) {
                return;
            }

            if (preg_match('/<svg[\s>]/i', $contents) !== 1 || $this->svgIsUnsafe($contents)) {
                $fail('El archivo SVG no es seguro (script, referencias externas o entidades XML). Sube un SVG limpio o una imagen PNG/WebP.');
            }
        };
    }

    private function svgIsUnsafe(string $contents): bool
    {
        $unsafePatterns = [
            '/<!DOCTYPE/i',                       // entidades / XXE
            '/<!ENTITY/i',
            '/<\s*(script|foreignObject|iframe|object|embed|form|animate|set)\b/i',
            '/\son\w+\s*=/i',                     // onclick, onload, ...
            '/(javascript|vbscript)\s*:/i',
            '/data\s*:\s*(text\/html|image\/svg)/i',
            // href/xlink:href/src solo a fragmentos internos (#id) o raster embebido
            '/\b(?:xlink:href|href|src)\s*=\s*(["\'])(?!#|data:image\/(?:png|jpe?g|gif|webp)[;,])/i',
            '/\b(?:xlink:href|href|src)\s*=\s*(?!["\'#])\S/i',
            '/url\s*\(\s*(?!["\']?#)/i',          // fill/style con url externa
            '/@import/i',
            '/expression\s*\(/i',
        ];

        foreach ($unsafePatterns as $pattern) {
            if (preg_match($pattern, $contents) === 1) {
                return true;
            }
        }

        return false;
    }
}
