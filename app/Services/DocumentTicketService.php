<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\Quotation;
use App\Models\SalesReturn;
use App\Models\Setting;

/**
 * Ticket térmico de cotización y devolución con el formato de la
 * sucursal/caja (TicketFormatService). Mismo texto para la vista web,
 * la impresora de red y WebUSB (directo, sin diálogo del navegador).
 */
class DocumentTicketService
{
    public function __construct(private readonly TicketFormatService $formats) {}

    public function quotation(Quotation $quotation, ?string $caja = null): array
    {
        $quotation->loadMissing(['customer', 'items.product', 'creator', 'warehouse.outlet']);
        $outlet = $quotation->warehouse?->outlet;
        $format = $this->formats->forOutlet($outlet, $caja);
        $w = $this->formats->charsPerLine($format);
        $money = fn ($v) => '$'.number_format((float) $v, 2);

        $lines = $this->header($outlet, $format, $w, 'COTIZACIÓN');
        $lines[] = $this->lr('Folio: '.$quotation->folio, now()->format('d/m/Y H:i'), $w);
        if ($format['show_seller'] && $quotation->creator?->name) {
            $lines[] = 'Atendió: '.$quotation->creator->name;
        }
        if ($format['show_customer'] && $quotation->customer?->name) {
            $lines[] = 'Cliente: '.$quotation->customer->name;
        }
        if ($quotation->valid_until) {
            $lines[] = 'Vigencia: '.$quotation->valid_until->format('d/m/Y');
        }
        $lines[] = str_repeat('-', $w);
        foreach ($quotation->items as $item) {
            $lines[] = mb_substr($item->description ?: ($item->product?->title ?? 'Producto'), 0, $w);
            $lines[] = $this->lr("{$item->qty}x @ {$money($item->unit_price)}", $money($item->line_total), $w);
        }
        $lines[] = str_repeat('-', $w);
        $lines[] = $this->lr('Subtotal', $money($quotation->subtotal), $w);
        if (($quotation->discount ?? 0) > 0) {
            $lines[] = $this->lr('Descuento', '-'.$money($quotation->discount), $w);
        }
        if ($format['show_tax'] && ($quotation->tax_total ?? 0) > 0) {
            $lines[] = $this->lr('IVA incluido', $money($quotation->tax_total), $w);
        }
        $lines[] = $this->lr('TOTAL', $money($quotation->total), $w);
        if ($quotation->note) {
            $lines[] = 'Nota: '.mb_substr($quotation->note, 0, $w * 2);
        }

        return $this->payload($outlet, $format, $lines, 'Cotización '.$quotation->folio);
    }

    public function salesReturn(SalesReturn $salesReturn, ?string $caja = null): array
    {
        $salesReturn->loadMissing(['customer', 'cashier', 'items.product', 'transaction', 'warehouse.outlet']);
        $outlet = $salesReturn->warehouse?->outlet;
        $format = $this->formats->forOutlet($outlet, $caja);
        $w = $this->formats->charsPerLine($format);
        $money = fn ($v) => '$'.number_format((float) $v, 2);

        $lines = $this->header($outlet, $format, $w, 'DEVOLUCIÓN');
        $lines[] = $this->lr('Folio: '.($salesReturn->code ?? $salesReturn->id), now()->format('d/m/Y H:i'), $w);
        if ($salesReturn->transaction?->invoice) {
            $lines[] = 'Remisión original: '.$salesReturn->transaction->invoice;
        }
        if ($format['show_seller'] && $salesReturn->cashier?->name) {
            $lines[] = 'Atendió: '.$salesReturn->cashier->name;
        }
        if ($format['show_customer'] && $salesReturn->customer?->name) {
            $lines[] = 'Cliente: '.$salesReturn->customer->name;
        }
        $lines[] = str_repeat('-', $w);
        foreach ($salesReturn->items as $item) {
            $lines[] = mb_substr($item->product?->title ?? 'Producto', 0, $w);
            $lines[] = $this->lr("{$item->qty_return}x @ {$money($item->unit_price)}", $money($item->subtotal), $w);
            if ($item->return_reason) {
                $lines[] = '  Motivo: '.mb_substr($item->return_reason, 0, $w - 10);
            }
        }
        $lines[] = str_repeat('-', $w);
        $lines[] = $this->lr('Total devolución', $money($salesReturn->total_return_amount), $w);
        if (($salesReturn->refund_amount ?? 0) > 0) {
            $lines[] = $this->lr('Reembolso', $money($salesReturn->refund_amount), $w);
        }
        if (($salesReturn->credited_amount ?? 0) > 0) {
            $lines[] = $this->lr('Saldo a favor', $money($salesReturn->credited_amount), $w);
        }
        if ($salesReturn->notes) {
            $lines[] = 'Nota: '.mb_substr($salesReturn->notes, 0, $w * 2);
        }

        return $this->payload($outlet, $format, $lines, 'Devolución '.($salesReturn->code ?? $salesReturn->id));
    }

    private function header(?Outlet $outlet, array $format, int $w, string $title): array
    {
        $lines = [$this->center(strtoupper((string) Setting::getForOutlet('store_name', $outlet, 'Tienda Médica Health Care')), $w)];
        if ($format['show_branch'] && $outlet?->name) {
            $lines[] = $this->center('Sucursal: '.$outlet->name, $w);
        }
        foreach (explode("\n", $this->formats->headerText($format)) as $headerLine) {
            if (trim($headerLine) !== '') {
                $lines[] = $this->center(trim($headerLine), $w);
            }
        }
        if ($address = Setting::getForOutlet('store_address', $outlet, '')) {
            $lines[] = $this->center($address, $w);
        }
        if ($phone = Setting::getForOutlet('store_phone', $outlet, '')) {
            $lines[] = $this->center('Tel: '.$phone, $w);
        }
        $lines[] = str_repeat('-', $w);
        $lines[] = $this->center($title, $w);

        return $lines;
    }

    private function payload(?Outlet $outlet, array $format, array $lines, string $title): array
    {
        $w = $this->formats->charsPerLine($format);
        $lines[] = str_repeat('-', $w);
        foreach (explode("\n", $this->formats->footerText($format)) as $footerLine) {
            if (trim($footerLine) !== '') {
                $lines[] = $this->center(trim($footerLine), $w);
            }
        }
        $lines[] = $this->center('¡Gracias!', $w);
        $lines[] = '';
        $lines[] = '';

        return [
            'title' => $title,
            'text' => implode("\n", $lines),
            'format' => $format,
            'logo_url' => $format['show_logo'] ? $this->formats->logoUrl($outlet) : null,
            'printer_mode' => Setting::getForOutlet('printer_mode', $outlet, 'usb'),
            'outlet' => $outlet,
        ];
    }

    private function center(string $text, int $w): string
    {
        return str_pad(mb_substr(trim($text), 0, $w), $w, ' ', STR_PAD_BOTH);
    }

    private function lr(string $l, string $r, int $w): string
    {
        $l = mb_substr($l, 0, max(1, $w - mb_strlen($r) - 1));

        return $l.str_repeat(' ', max(1, $w - mb_strlen($l) - mb_strlen($r))).$r;
    }
}
