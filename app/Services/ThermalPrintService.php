<?php

namespace App\Services;

use App\Enums\OrderType;
use App\Models\CashierShift;
use App\Models\Setting;
use App\Models\ShiftCashMovement;
use App\Models\Transaction;

class ThermalPrintService
{
    /**
     * Ticket de venta según el formato de la sucursal/caja
     * (TicketFormatService). $paperSize se conserva por compatibilidad:
     * si se pasa explícito manda sobre el papel del formato.
     */
    public function generateReceiptText(Transaction $transaction, ?string $paperSize = null, ?string $caja = null): string
    {
        $outlet = $transaction->warehouse?->outlet;
        $formats = app(TicketFormatService::class);
        // Papel 58/80 de la caja de la venta por defecto.
        $format = $formats->forRegister($outlet, $transaction->cashRegister, $caja);
        if ($paperSize !== null) {
            $format['paper_size'] = $paperSize === '58mm' ? '58mm' : '80mm';
            $format['chars_per_line'] = 0;
        }
        $storeName = Setting::getForOutlet('store_name', $outlet, 'Tienda');
        $storeAddress = Setting::getForOutlet('store_address', $outlet, '');
        $storePhone = Setting::getForOutlet('store_phone', $outlet, '');
        $maxWidth = $formats->charsPerLine($format);

        $lines = [];
        $lines[] = '';
        $lines[] = $this->center(strtoupper($storeName ?? 'TU TIENDA'), $maxWidth);
        if ($format['show_branch'] && $outlet?->name) {
            $lines[] = $this->center('Sucursal: '.$outlet->name, $maxWidth);
        }
        foreach (explode("\n", $formats->headerText($format)) as $headerLine) {
            if (trim($headerLine) !== '') {
                $lines[] = $this->center(trim($headerLine), $maxWidth);
            }
        }
        if ($storeAddress) {
            $lines[] = $this->center($storeAddress, $maxWidth);
        }
        if ($storePhone) {
            $lines[] = $this->center('Tel: '.$storePhone, $maxWidth);
        }
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->center('REMISIÓN', $maxWidth);
        $lines[] = $this->left('Remisión: '.($transaction->invoice ?? ''), $maxWidth);
        $lines[] = $this->left('Fecha: '.($transaction->created_at?->format('d/m/Y H:i') ?? ''), $maxWidth);
        if ($transaction->cashRegister) {
            $lines[] = $this->left('Caja: '.$transaction->cashRegister->name, $maxWidth);
        }
        if ($format['show_seller']) {
            $lines[] = $this->left('Vendedor: '.($transaction->cashier?->name ?? '-'), $maxWidth);
        }
        if ($format['show_customer']) {
            $lines[] = $this->left('Cliente: '.($transaction->customer?->name ?? 'Venta a Público'), $maxWidth);
        }
        if ($transaction->order_type instanceof OrderType) {
            $lines[] = $this->left('Tipo: '.$transaction->order_type->label(), $maxWidth);
        }
        $lines[] = $this->line($maxWidth);

        $transaction->loadMissing(['details.product']);

        foreach ($transaction->details as $detail) {
            $title = mb_substr($detail->product?->title ?? 'Producto', 0, $maxWidth - 10);
            $linePrice = number_format((int) $detail->price, 0, '.', ',');
            $lineTotal = "{$detail->qty}x @ ".number_format((int) ($detail->unit_price ?: $detail->price / max(1, $detail->qty)), 0, '.', ',');
            $lines[] = $this->left($title, $maxWidth);

            if ($detail->note) {
                $lines[] = $this->left('  Nota: '.mb_substr($detail->note, 0, $maxWidth - 12), $maxWidth);
            }

            $lines[] = $this->leftRight($lineTotal, $linePrice, $maxWidth);
        }

        $lines[] = $this->line($maxWidth);
        $subtotal = ($transaction->grand_total ?? 0) + ($transaction->discount ?? 0) - ($transaction->shipping_cost ?? 0) - ($transaction->tax_total ?? 0);
        $lines[] = $this->leftRight('Subtotal', number_format($subtotal, 0, '.', ','), $maxWidth);
        if (($transaction->discount ?? 0) > 0) {
            $lines[] = $this->leftRight('Descuento', '-'.number_format((int) $transaction->discount, 0, '.', ','), $maxWidth);
        }
        if ($format['show_tax'] && ($transaction->tax_total ?? 0) > 0) {
            $lines[] = $this->leftRight('IVA incluido', number_format((int) $transaction->tax_total, 0, '.', ','), $maxWidth);
        }
        if ($format['show_shipping'] && ($transaction->shipping_cost ?? 0) > 0) {
            $lines[] = $this->leftRight('Envío', number_format((int) $transaction->shipping_cost, 0, '.', ','), $maxWidth);
        }
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('TOTAL', number_format((int) $transaction->grand_total, 0, '.', ','), $maxWidth);

        $tenders = $transaction->relationLoaded('tenders')
            ? $transaction->tenders
            : $transaction->tenders()->get();

        if ($tenders->isNotEmpty()) {
            foreach ($tenders as $tender) {
                $label = match ($tender->method) {
                    'cash' => 'Efectivo',
                    'bank_transfer' => 'Transferencia',
                    'card' => 'Tarjeta',
                    'mercado_pago' => 'Mercado Pago',
                    'midtrans' => 'Midtrans',
                    'xendit' => 'Xendit',
                    'qris' => 'QRIS',
                    default => ucfirst(str_replace('_', ' ', $tender->method)),
                };
                $lines[] = $this->leftRight($label, number_format((int) $tender->amount, 0, '.', ','), $maxWidth);
                if ($tender->method === 'cash' && $tender->change > 0) {
                    $lines[] = $this->leftRight('Cambio', number_format((int) $tender->change, 0, '.', ','), $maxWidth);
                }
            }
        } elseif ($transaction->payment_method === 'cash' && $transaction->cash > 0) {
            $lines[] = $this->leftRight('Efectivo', number_format((int) $transaction->cash, 0, '.', ','), $maxWidth);
            if (($transaction->change ?? 0) > 0) {
                $lines[] = $this->leftRight('Cambio', number_format((int) $transaction->change, 0, '.', ','), $maxWidth);
            }
        }

        if ($format['show_delivery'] && ($transaction->order_type?->value ?? $transaction->order_type) === 'delivery') {
            $lines[] = $this->line($maxWidth);
            $lines[] = $this->left('Entrega: '.($transaction->delivery_type === 'parcel' ? 'Paquetería' : 'Local'), $maxWidth);
            foreach ([$transaction->recipient_name, $transaction->recipient_phone, $transaction->delivery_street,
                implode(', ', array_filter([$transaction->delivery_colonia, $transaction->delivery_municipio, $transaction->delivery_estado, $transaction->delivery_cp])),
                $transaction->courier,
                $transaction->tracking_number ? 'Guía: '.$transaction->tracking_number : null] as $deliveryLine) {
                if ($deliveryLine) {
                    $lines[] = $this->left((string) $deliveryLine, $maxWidth);
                }
            }
            if ($format['show_shipping'] && ($transaction->delivery_shipping_cost ?? 0) > 0) {
                $lines[] = $this->leftRight('Costo de envío', number_format((int) $transaction->delivery_shipping_cost, 0, '.', ',').($transaction->shipping_included_in_total ? ' (incl.)' : ' (no incl.)'), $maxWidth);
            }
        }
        $lines[] = $this->line($maxWidth);
        if ($transaction->note) {
            foreach (explode("\n", wordwrap($transaction->note, $maxWidth, "\n", true)) as $noteLine) {
                $lines[] = $this->left('Nota: '.$noteLine, $maxWidth);
            }
        }
        foreach (explode("\n", $formats->footerText($format)) as $footerLine) {
            if (trim($footerLine) !== '') {
                $lines[] = $this->center(trim($footerLine), $maxWidth);
            }
        }
        $lines[] = $this->center('Gracias por su compra', $maxWidth);
        $lines[] = $this->center('Mercancía vendida no se aceptan', $maxWidth);
        $lines[] = $this->center('cambios ni devoluciones', $maxWidth);
        $lines[] = '';
        $lines[] = '';

        return implode("\n", $lines);
    }

    public function generateReceiptHtml(Transaction $transaction, ?string $caja = null): string
    {
        $format = app(TicketFormatService::class)
            ->forRegister($transaction->warehouse?->outlet, $transaction->cashRegister, $caja);
        $text = $this->generateReceiptText($transaction, null, $caja);
        $width = $format['paper_size'] === '58mm' ? '58mm' : '80mm';

        return '<pre style="font-family:monospace;font-size:12px;line-height:1.4;width:'.$width.';margin:0;padding:4mm;">'.e($text).'</pre>';
    }

    public function generateShiftReportText(CashierShift $shift, ?string $paperSize = null, string $reportType = 'X'): string
    {
        // Sin papel explícito manda el de la caja del turno (58/80).
        $paperSize ??= $shift->cashRegister?->paperSizeLabel() ?? '80mm';
        $outlet = $shift->warehouse?->outlet;
        $storeName = Setting::getForOutlet('store_name', $outlet, 'Tienda');
        $storeAddress = Setting::getForOutlet('store_address', $outlet, '');
        $maxWidth = $paperSize === '58mm' ? 32 : 48;
        $isX = $reportType === 'X';

        $lines = [];
        $lines[] = '';
        $lines[] = $this->center(strtoupper($storeName ?? 'TU TIENDA'), $maxWidth);
        if ($ticketHeader = Setting::get('brand_ticket_header', '')) {
            $lines[] = $this->center($ticketHeader, $maxWidth);
        }
        if ($storeAddress) {
            $lines[] = $this->center($storeAddress, $maxWidth);
        }
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->center("REPORTE {$reportType} — TURNO #{$shift->id}", $maxWidth);
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->left('Cajero: '.($shift->user?->name ?? '-'), $maxWidth);
        if ($shift->cashRegister) {
            $lines[] = $this->left('Caja: '.$shift->cashRegister->name.' ('.$shift->cashRegister->code.')', $maxWidth);
        }
        $lines[] = $this->left('Almacén: '.($shift->warehouse?->name ?? '-'), $maxWidth);
        $lines[] = $this->left('Apertura: '.($shift->opened_at?->format('d/m/Y H:i') ?? '-'), $maxWidth);

        if ($shift->closed_at) {
            $lines[] = $this->left('Cierre: '.$shift->closed_at->format('d/m/Y H:i'), $maxWidth);
        }

        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('Ventas en efectivo', number_format((int) $shift->cash_sales_total, 0, '.', ','), $maxWidth);
        $lines[] = $this->leftRight('Ventas no efectivo', number_format((int) $shift->non_cash_sales_total, 0, '.', ','), $maxWidth);
        $lines[] = $this->leftRight('Devoluciones efectivo', '-'.number_format((int) $shift->cash_refund_total, 0, '.', ','), $maxWidth);
        $lines[] = $this->leftRight('Devoluciones no efectivo', '-'.number_format((int) $shift->non_cash_refund_total, 0, '.', ','), $maxWidth);

        if ($shift->relationLoaded('cashMovements')) {
            $movements = $shift->cashMovements;
        } else {
            $movements = $shift->cashMovements()->get();
        }

        foreach ($movements as $movement) {
            $label = $movement->type === ShiftCashMovement::TYPE_IN ? 'Entrada de efectivo' : 'Salida de efectivo';
            $lines[] = $this->leftRight($label, number_format((int) $movement->amount, 0, '.', ','), $maxWidth);
            if ($movement->note) {
                $lines[] = $this->left('  ('.mb_substr($movement->note, 0, $maxWidth - 3).')', $maxWidth);
            }
        }

        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('Total transacciones', (string) $shift->transactions_count, $maxWidth);
        $lines[] = $this->leftRight('Total devoluciones', (string) $shift->sales_returns_count, $maxWidth);
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('FONDO INICIAL', number_format((int) $shift->opening_cash, 0, '.', ','), $maxWidth);
        $lines[] = $this->leftRight('EFECTIVO ESPERADO', number_format((int) $shift->expected_cash, 0, '.', ','), $maxWidth);

        if ($shift->actual_cash !== null) {
            $lines[] = $this->leftRight('EFECTIVO FÍSICO', number_format((int) $shift->actual_cash, 0, '.', ','), $maxWidth);
            $diffLabel = ($shift->cash_difference ?? 0) === 0
                ? 'DIFERENCIA (CUADRA)'
                : 'DIFERENCIA';
            $lines[] = $this->leftRight($diffLabel, number_format((int) $shift->cash_difference, 0, '.', ','), $maxWidth);
        }

        $lines[] = $this->line($maxWidth);

        if ($shift->close_notes) {
            $lines[] = $this->left('Nota: '.mb_substr($shift->close_notes, 0, $maxWidth - 9), $maxWidth);
        }

        $lines[] = $this->center($isX
            ? 'Reporte parcial — turno en curso'
            : 'Reporte final de cierre de turno',
            $maxWidth);
        $lines[] = $this->center('Impreso '.now()->format('d/m/Y H:i'), $maxWidth);
        $lines[] = '';
        $lines[] = '';

        return implode("\n", $lines);
    }

    public function generateShiftReportHtml(CashierShift $shift, string $reportType = 'X'): string
    {
        $width = $shift->cashRegister?->paperSizeLabel() ?? '80mm';
        $text = $this->generateShiftReportText($shift, $width, $reportType);

        return '<pre style="font-family:monospace;font-size:12px;line-height:1.4;width:'.$width.';margin:0;padding:4mm;">'.e($text).'</pre>';
    }

    private function center(string $text, int $width): string
    {
        $text = trim($text);
        $len = mb_strlen($text);
        if ($len >= $width) {
            return mb_substr($text, 0, $width);
        }
        $pad = (int) (($width - $len) / 2);

        return str_repeat(' ', max(0, $pad)).$text;
    }

    private function left(string $text, int $width): string
    {
        return mb_substr($text, 0, $width);
    }

    private function leftRight(string $left, string $right, int $width): string
    {
        $left = mb_substr($left, 0, $width - 15);
        $right = mb_substr($right, 0, 14);
        $dots = $width - mb_strlen($left) - mb_strlen($right);
        if ($dots < 1) {
            return $left.' '.$right;
        }

        return $left.str_repeat(' ', $dots).$right;
    }

    private function line(int $width): string
    {
        return str_repeat('-', $width);
    }
}
