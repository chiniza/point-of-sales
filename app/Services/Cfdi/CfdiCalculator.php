<?php

namespace App\Services\Cfdi;

use App\Models\Transaction;

/**
 * Desglose fiscal a centavos desde montos POS en pesos enteros.
 * El total cobrado NO cambia: suma de (importe neto + IVA) por concepto
 * = grand_total de la venta, exacto al centavo.
 */
class CfdiCalculator
{
    /**
     * @return array{items: array<int,array>, subtotal: float, impuestos: float, total: float}
     */
    public function fromTransaction(Transaction $transaction): array
    {
        $transaction->loadMissing('details.product');
        $lines = [];
        foreach ($transaction->details as $detail) {
            $product = $detail->product;
            $rate = $product ? ((float) $product->tax_rate) / 100 : 0.16;
            $lines[] = [
                'transaction_detail_id' => $detail->id,
                'clave_prod_serv' => $product?->sat_clave_prod_serv ?: config('cfdi.defaults.clave_prod_serv'),
                'cantidad' => max(1, (int) $detail->qty),
                'clave_unidad' => $product?->sat_clave_unidad ?: config('cfdi.defaults.clave_unidad'),
                'descripcion' => $product?->title ?: 'Producto',
                'objeto_imp' => $product?->sat_objeto_imp ?: '02',
                'tax_rate' => $rate,
                'gross' => (float) $detail->price, // total de línea con IVA incluido
            ];
        }

        return $this->calculate($lines, (float) $transaction->grand_total);
    }

    /**
     * @param  array<int,array>  $lines  cada línea trae gross (con IVA), cantidad, tax_rate
     */
    public function calculate(array $lines, float $grandTotal): array
    {
        $grossSum = array_sum(array_column($lines, 'gross'));
        // Ajuste a nivel venta (descuento manual, lealtad, envío) repartido
        // proporcionalmente para que el total fiscal = total cobrado.
        $adjustment = round($grandTotal - $grossSum, 2);
        if ($lines && abs($adjustment) >= 0.01) {
            $allocated = 0.0;
            $last = count($lines) - 1;
            foreach ($lines as $i => &$line) {
                $share = $i === $last
                    ? round($adjustment - $allocated, 2)
                    : round($adjustment * ($grossSum > 0 ? $line['gross'] / $grossSum : 1 / count($lines)), 2);
                $line['gross'] = round($line['gross'] + $share, 2);
                $allocated = round($allocated + $share, 2);
            }
            unset($line);
        }

        $items = [];
        $subtotal = 0.0;
        $impuestos = 0.0;
        foreach ($lines as $line) {
            $gross = round((float) $line['gross'], 2);
            $rate = (float) $line['tax_rate'];
            if (($line['objeto_imp'] ?? '02') === '01') {
                $net = $gross;
                $tax = 0.0;
            } else {
                $net = round($gross / (1 + $rate), 2);
                $tax = round($gross - $net, 2);
            }
            $qty = max(1, (float) $line['cantidad']);
            $items[] = [
                'transaction_detail_id' => $line['transaction_detail_id'] ?? null,
                'clave_prod_serv' => $line['clave_prod_serv'],
                'cantidad' => $qty,
                'clave_unidad' => $line['clave_unidad'],
                'descripcion' => $line['descripcion'],
                'valor_unitario' => round($net / $qty, 6),
                'importe' => $net,
                'descuento' => 0.0,
                'objeto_imp' => $line['objeto_imp'] ?? '02',
                'tax_rate' => $rate,
                'tax_base' => $net,
                'tax_importe' => $tax,
            ];
            $subtotal = round($subtotal + $net, 2);
            $impuestos = round($impuestos + $tax, 2);
        }

        return [
            'items' => $items,
            'subtotal' => $subtotal,
            'impuestos' => $impuestos,
            'total' => round($subtotal + $impuestos, 2),
        ];
    }

    /** Agrupa traslados por tasa para el nodo Impuestos del XML. */
    public static function trasladosPorTasa(array $items): array
    {
        $groups = [];
        foreach ($items as $item) {
            if (($item['objeto_imp'] ?? '02') === '01') {
                continue;
            }
            $key = number_format((float) $item['tax_rate'], 6, '.', '');
            $groups[$key] ??= ['base' => 0.0, 'tasa' => (float) $item['tax_rate'], 'importe' => 0.0];
            $groups[$key]['base'] = round($groups[$key]['base'] + (float) $item['tax_base'], 2);
            $groups[$key]['importe'] = round($groups[$key]['importe'] + (float) $item['tax_importe'], 2);
        }

        return array_values($groups);
    }
}
