<?php

namespace App\Services;

use App\Models\CashRegister;
use App\Models\Outlet;
use App\Models\Setting;

/**
 * Formato de ticket térmico por sucursal y por caja.
 *
 * Se guarda como JSON en el setting `ticket_format` de la sucursal:
 * {"default": {...}, "cajas": {"Caja 1": {...}}}. El perfil se busca por
 * nombre de caja (el de la entidad CashRegister de la venta/turno, o el
 * nombre libre que la computadora guarda en localStorage); si no existe
 * se usa el predeterminado de la sucursal. Sin formato guardado se usan
 * los defaults (papel heredado de `printer_paper_size`). Con caja
 * entidad, su paper_size 58/80 manda sobre el papel del perfil.
 */
class TicketFormatService
{
    public const SETTING_KEY = 'ticket_format';

    /** Campos booleanos mostrar/ocultar del ticket. */
    public const TOGGLES = [
        'show_logo', 'show_customer', 'show_seller', 'show_branch',
        'show_tax', 'show_shipping', 'show_delivery', 'show_rental',
        'auto_cut',
    ];

    public function defaults(?Outlet $outlet = null, bool $skipLegacyPaper = false): array
    {
        return [
            'paper_size' => ! $skipLegacyPaper && Setting::getForOutlet('printer_paper_size', $outlet, '80mm') === '58mm' ? '58mm' : '80mm',
            // 0 = automático según papel (58mm: 32, 80mm: 48).
            'chars_per_line' => 0,
            'show_logo' => true,
            'header_text' => '',
            'footer_text' => '',
            'show_customer' => true,
            'show_seller' => true,
            'show_branch' => true,
            'show_tax' => true,
            'show_shipping' => true,
            'show_delivery' => true,
            'show_rental' => true,
            'auto_cut' => true,
            // cash = solo ventas en efectivo (comportamiento previo).
            'open_drawer' => 'cash',
        ];
    }

    /** Normaliza un formato parcial/inseguro a la forma completa. */
    public function normalize(array $format, ?Outlet $outlet = null): array
    {
        // Sin papel en el formato se hereda el legado; con papel no se
        // consulta (SharedProps corre en cada request).
        $normalized = $this->defaults(
            in_array($format['paper_size'] ?? null, ['58mm', '80mm'], true) ? null : $outlet,
            isset($format['paper_size'])
        );

        if (in_array($format['paper_size'] ?? null, ['58mm', '80mm'], true)) {
            $normalized['paper_size'] = $format['paper_size'];
        }
        $chars = (int) ($format['chars_per_line'] ?? 0);
        $normalized['chars_per_line'] = $chars === 0 ? 0 : max(24, min(64, $chars));
        foreach (self::TOGGLES as $toggle) {
            if (array_key_exists($toggle, $format)) {
                $normalized[$toggle] = filter_var($format[$toggle], FILTER_VALIDATE_BOOL);
            }
        }
        foreach (['header_text', 'footer_text'] as $text) {
            if (isset($format[$text]) && is_string($format[$text])) {
                $normalized[$text] = mb_substr(trim($format[$text]), 0, 500);
            }
        }
        if (in_array($format['open_drawer'] ?? null, ['cash', 'always', 'never'], true)) {
            $normalized['open_drawer'] = $format['open_drawer'];
        }

        return $normalized;
    }

    /** Ancho efectivo en caracteres del formato. */
    public function charsPerLine(array $format): int
    {
        $chars = (int) ($format['chars_per_line'] ?? 0);
        if ($chars > 0) {
            return max(24, min(64, $chars));
        }

        return ($format['paper_size'] ?? '80mm') === '58mm' ? 32 : 48;
    }

    /**
     * Todos los perfiles de la sucursal: ['default' => formato,
     * 'cajas' => [nombre => formato]] ya normalizados.
     */
    public function allForOutlet(?Outlet $outlet): array
    {
        $raw = Setting::getForOutlet(self::SETTING_KEY, $outlet);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $decoded = is_array($decoded) ? $decoded : [];

        $cajas = [];
        foreach ((array) ($decoded['cajas'] ?? []) as $name => $format) {
            if (is_array($format) && trim((string) $name) !== '') {
                $cajas[mb_substr(trim((string) $name), 0, 60)] = $this->normalize($format, $outlet);
            }
        }

        return [
            'default' => $this->normalize((array) ($decoded['default'] ?? []), $outlet),
            'cajas' => $cajas,
        ];
    }

    /** Formato efectivo: perfil de la caja si existe, si no el de la sucursal. */
    public function forOutlet(?Outlet $outlet, ?string $caja = null): array
    {
        $all = $this->allForOutlet($outlet);
        $caja = $caja !== null ? trim($caja) : '';

        return $caja !== '' && isset($all['cajas'][$caja])
            ? $all['cajas'][$caja]
            : $all['default'];
    }

    /**
     * Formato efectivo de una venta/turno con caja entidad: perfil por
     * nombre de la caja (o el nombre libre del navegador si se pasa) y
     * papel 58/80 de la propia caja por defecto.
     */
    public function forRegister(?Outlet $outlet, ?CashRegister $register, ?string $caja = null): array
    {
        $format = $this->forOutlet($outlet, $caja ?? $register?->name);

        if ($register) {
            $paper = $register->paperSizeLabel();
            if ($format['paper_size'] !== $paper) {
                $format['paper_size'] = $paper;
                // El ancho en caracteres del perfil era para otro papel.
                $format['chars_per_line'] = 0;
            }
        }

        return $format;
    }

    /**
     * Guarda el formato de una caja (o el predeterminado si $caja es
     * vacío). Al guardar el predeterminado se sincroniza el setting
     * legado `printer_paper_size` para el resto del sistema.
     */
    public function saveForOutlet(?Outlet $outlet, ?string $caja, array $format): array
    {
        $all = $this->allForOutlet($outlet);
        $normalized = $this->normalize($format, $outlet);
        $caja = $caja !== null ? mb_substr(trim($caja), 0, 60) : '';

        if ($caja !== '') {
            $all['cajas'][$caja] = $normalized;
        } else {
            $all['default'] = $normalized;
            Setting::setForOutlet('printer_paper_size', $normalized['paper_size'], $outlet, 'Tamaño de papel de la impresora térmica');
        }

        Setting::setForOutlet(
            self::SETTING_KEY,
            json_encode($all, JSON_UNESCAPED_UNICODE),
            $outlet,
            'Formato de ticket térmico por sucursal/caja (58/80mm, campos, corte, cajón)'
        );

        return $normalized;
    }

    /** Encabezado efectivo: el del formato o el de marca global. */
    public function headerText(array $format): string
    {
        return trim((string) ($format['header_text'] ?? '')) ?: trim((string) Setting::get('brand_ticket_header', ''));
    }

    public function footerText(array $format): string
    {
        return trim((string) ($format['footer_text'] ?? '')) ?: trim((string) Setting::get('brand_ticket_footer', ''));
    }

    /** URL del logo de la sucursal (para vista previa / impresión web). */
    public function logoUrl(?Outlet $outlet): ?string
    {
        $logo = Setting::getForOutlet('store_logo', $outlet);
        if (! $logo) {
            return null;
        }

        return str_starts_with($logo, 'http') || str_starts_with($logo, '/storage')
            ? $logo
            : asset('storage/'.ltrim($logo, '/'));
    }
}
