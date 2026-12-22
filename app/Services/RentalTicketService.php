<?php

namespace App\Services;

use App\Models\Rental;
use App\Models\Setting;

/**
 * Ticket de renta para caja: mismos datos en web (blade imprimible) y
 * en texto térmico 58/80mm (impresora de red / ESC/POS).
 * Al entregar: renta + depósito = total a cobrar. Al devolver: mora +
 * daño contra depósito, depósito a regresar y diferencia a cobrar.
 */
class RentalTicketService
{
    public function data(Rental $rental): array
    {
        $rental->loadMissing([
            'unit.product', 'customer', 'warehouseOut.outlet',
            'warehouseReturn', 'creator',
        ]);

        $outlet = $rental->warehouseOut?->outlet;
        $returned = $rental->status === 'devuelta';
        $charges = round((float) $rental->late_fee + (float) $rental->damage_charge, 2);

        $formats = app(TicketFormatService::class);
        $format = $formats->forOutlet($outlet);

        return [
            'format' => $format,
            'logo_url' => $format['show_logo'] ? $formats->logoUrl($outlet) : null,
            'header_text' => $formats->headerText($format),
            'footer_text' => $formats->footerText($format),
            'printer_mode' => Setting::getForOutlet('printer_mode', $outlet, 'usb'),
            'store_name' => Setting::getForOutlet('store_name', $outlet, 'Tienda Médica Health Care'),
            'store_address' => Setting::getForOutlet('store_address', $outlet, ''),
            'store_phone' => Setting::getForOutlet('store_phone', $outlet, ''),
            'title' => $returned ? 'DEVOLUCIÓN DE RENTA' : 'TICKET DE RENTA',
            'folio' => $rental->folio,
            'status' => $rental->effective_status,
            'branch' => $rental->warehouseOut?->name,
            'branch_return' => $rental->warehouseReturn?->name,
            'cashier' => $rental->creator?->name,
            'customer_name' => $rental->customer?->name,
            'customer_phone' => $rental->customer?->no_telp,
            'customer_rfc' => $rental->customer?->rfc,
            'equipment' => $rental->unit?->product?->title,
            'serial_number' => $rental->unit?->serial_number,
            'starts_at' => $rental->starts_at?->format('d/m/Y H:i'),
            'due_at' => $rental->due_at?->format('d/m/Y H:i'),
            'returned_at' => $rental->returned_at?->format('d/m/Y H:i'),
            'rate_type' => $rental->rate_type,
            'rate_amount' => (float) $rental->rate_amount,
            'periods' => (int) $rental->periods,
            'rent_total' => (float) $rental->rent_total,
            'deposit_amount' => (float) $rental->deposit_amount,
            'late_fee_per_day' => (float) $rental->late_fee_per_day,
            'late_days' => (int) $rental->late_days,
            'late_fee' => (float) $rental->late_fee,
            'damage_charge' => (float) $rental->damage_charge,
            'return_condition' => $rental->return_condition,
            'deposit_returned' => $rental->deposit_returned !== null
                ? (float) $rental->deposit_returned : null,
            'charges_total' => $charges,
            // Entrega: renta + depósito. Devolución: diferencia si los
            // cargos superan el depósito (si no, se regresa depósito).
            'total' => $returned
                ? round(max(0, $charges - (float) $rental->deposit_amount), 2)
                : round((float) $rental->rent_total + (float) $rental->deposit_amount, 2),
            'total_label' => $returned ? 'TOTAL A COBRAR' : 'TOTAL A COBRAR',
            'notes' => $rental->notes,
            'printed_at' => now()->format('d/m/Y H:i'),
        ];
    }

    public function text(Rental $rental, ?string $paperSize = null, ?string $caja = null): string
    {
        $d = $this->data($rental);
        $formats = app(TicketFormatService::class);
        $format = $caja !== null
            ? $formats->forOutlet($rental->warehouseOut?->outlet, $caja)
            : $d['format'];
        if ($paperSize !== null) {
            $format['paper_size'] = $paperSize === '58mm' ? '58mm' : '80mm';
            $format['chars_per_line'] = 0;
        }
        $w = $formats->charsPerLine($format);
        $money = fn ($v) => '$'.number_format((float) $v, 2);
        $center = fn ($t) => str_pad(mb_substr((string) $t, 0, $w), $w, ' ', STR_PAD_BOTH);
        $lr = function ($l, $r) use ($w) {
            $r = (string) $r;
            $l = mb_substr((string) $l, 0, max(1, $w - mb_strlen($r) - 1));

            return $l.str_repeat(' ', max(1, $w - mb_strlen($l) - mb_strlen($r))).$r;
        };
        $line = str_repeat('-', $w);

        $lines = [
            $center(strtoupper((string) $d['store_name'])),
        ];
        if ($format['show_branch'] && $d['branch']) {
            $lines[] = $center('Sucursal: '.$d['branch']);
        }
        foreach (explode("\n", $d['header_text']) as $headerLine) {
            if (trim($headerLine) !== '') {
                $lines[] = $center(trim($headerLine));
            }
        }
        if ($d['store_address']) {
            $lines[] = $center($d['store_address']);
        }
        if ($d['store_phone']) {
            $lines[] = $center('Tel: '.$d['store_phone']);
        }
        $lines[] = $line;
        $lines[] = $center($d['title']);
        $lines[] = $lr('Folio: '.$d['folio'], $d['printed_at']);
        if ($format['show_seller'] && $d['cashier']) {
            $lines[] = 'Atendió: '.$d['cashier'];
        }
        if ($format['show_customer']) {
            $lines[] = $line;
            $lines[] = 'Cliente: '.$d['customer_name'];
            if ($d['customer_phone']) {
                $lines[] = 'Tel: '.$d['customer_phone'];
            }
            if ($d['customer_rfc']) {
                $lines[] = 'RFC: '.$d['customer_rfc'];
            }
        }
        $lines[] = $line;
        $lines[] = 'Equipo: '.$d['equipment'];
        $lines[] = 'Serie: '.$d['serial_number'];
        $lines[] = 'Entrega: '.$d['starts_at'];
        $lines[] = 'Devolución pactada: '.$d['due_at'];
        if ($d['returned_at']) {
            $lines[] = 'Devuelto: '.$d['returned_at']
                .($d['branch_return'] ? ' en '.$d['branch_return'] : '');
        }
        $lines[] = $line;
        if ($format['show_rental']) {
            $rateLabel = ['dia' => 'día', 'semana' => 'semana', 'mes' => 'mes'][$d['rate_type']] ?? $d['rate_type'];
            $lines[] = $lr("Renta ({$d['periods']} x {$rateLabel} {$money($d['rate_amount'])})", $money($d['rent_total']));
            $lines[] = $lr('Depósito en garantía', $money($d['deposit_amount']));
            if ($d['status'] === 'devuelta') {
                $lines[] = $lr("Mora ({$d['late_days']} día(s))", $money($d['late_fee']));
                $lines[] = $lr('Cargo por daño', $money($d['damage_charge']));
                if ($d['return_condition']) {
                    $lines[] = 'Estado: '.mb_substr($d['return_condition'], 0, $w - 8);
                }
                $lines[] = $lr('Depósito a regresar', $money($d['deposit_returned'] ?? 0));
            } else {
                $lines[] = $lr('Mora por día de atraso', $money($d['late_fee_per_day']));
            }
        }
        $lines[] = $line;
        $lines[] = $lr($d['total_label'], $money($d['total']));
        $lines[] = $line;
        if ($d['notes']) {
            $lines[] = 'Notas: '.mb_substr($d['notes'], 0, $w - 7);
        }
        foreach (explode("\n", $d['footer_text']) as $footerLine) {
            if (trim($footerLine) !== '') {
                $lines[] = $center(trim($footerLine));
            }
        }
        $lines[] = $center('Conserve este ticket');
        $lines[] = $center('para la devolución del equipo');
        $lines[] = '';
        $lines[] = '';

        return implode("\n", $lines);
    }
}
