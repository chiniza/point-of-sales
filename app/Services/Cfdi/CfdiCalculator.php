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
                'clave_unidad' => strtoupper($product?->sat_clave_unidad ?: config('cfdi.defaults.clave_unidad')),
                'descripcion' => mb_substr(trim($product?->title ?: 'Producto'), 0, 1000),
                'objeto_imp' => $product?->sat_objeto_imp ?: '02',
                'tax_rate' => $rate,
                'gross' => (float) $detail->price, // total de línea con IVA incluido
            ];
        }

        // Envío paquetería cobrado al cliente: concepto propio gravado al
        // 16% aunque la mercancía sea 0%. Sin esto, el ajuste a nivel venta
        // lo repartía entre productos y el IVA salía a la tasa de ellos.
        // El descuento no lo toca (en el POS descuenta solo mercancía).
        $shipping = $transaction->includedShippingCost();
        if ($shipping > 0) {
            $lines[] = [
                'transaction_detail_id' => null,
                'clave_prod_serv' => config('cfdi.defaults.clave_envio', '78102200'),
                'cantidad' => 1,
                'clave_unidad' => 'E48',
                'descripcion' => 'Envío',
                'objeto_imp' => '02',
                'tax_rate' => 0.16,
                'gross' => $shipping,
                'exclude_from_adjustment' => true,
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
        // Ajuste a nivel venta (descuento manual, lealtad) repartido
        // proporcionalmente entre la mercancía para que el total fiscal =
        // total cobrado. El envío queda fuera: el descuento no lo toca.
        $adjustment = round($grandTotal - $grossSum, 2);
        $adjustable = array_keys(array_filter($lines, fn ($l) => empty($l['exclude_from_adjustment'])));
        if (! $adjustable) {
            $adjustable = array_keys($lines);
        }
        if ($lines && abs($adjustment) >= 0.01) {
            $adjustableSum = array_sum(array_map(fn ($i) => $lines[$i]['gross'], $adjustable));
            $allocated = 0.0;
            $last = end($adjustable);
            foreach ($adjustable as $i) {
                $share = $i === $last
                    ? round($adjustment - $allocated, 2)
                    : round($adjustment * ($adjustableSum > 0 ? $lines[$i]['gross'] / $adjustableSum : 1 / count($adjustable)), 2);
                $lines[$i]['gross'] = round($lines[$i]['gross'] + $share, 2);
                $allocated = round($allocated + $share, 2);
            }
        }

        $items = [];
        $subtotal = 0.0;
        $impuestos = 0.0;
        foreach ($lines as $line) {
            $gross = round((float) $line['gross'], 2);
            $rate = (float) $line['tax_rate'];
            // Solo ObjetoImp 02 desglosa traslado. 01 (no objeto), 03 (no
            // obligado al desglose) y 04 (no causa) llevan el importe
            // completo sin nodo de impuestos; tratarlos como 02 inventaba
            // un IVA desglosado que el SAT no espera.
            if (($line['objeto_imp'] ?? '02') !== '02') {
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
                'tax_rate' => ($line['objeto_imp'] ?? '02') === '02' ? $rate : 0.0,
                'tax_base' => ($line['objeto_imp'] ?? '02') === '02' ? $net : 0.0,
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
            if (($item['objeto_imp'] ?? '02') !== '02') {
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
