<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #111; }
h1 { font-size: 16px; margin: 0 0 4px; }
table { width: 100%; border-collapse: collapse; margin-top: 10px; }
th, td { border: 1px solid #ccc; padding: 4px 6px; text-align: left; }
td.num, th.num { text-align: right; }
.badge { display: inline-block; padding: 2px 8px; border: 1px solid #b45309; color: #b45309; border-radius: 4px; font-weight: bold; }
.muted { color: #555; }
</style>
</head>
<body>
<h1>{{ $invoice->emisor_nombre }}</h1>
<div class="muted">RFC {{ $invoice->emisor_rfc }} · Régimen {{ $invoice->emisor_regimen }} · CP {{ $invoice->lugar_expedicion }}</div>
<h2>CFDI {{ $invoice->tipo === 'P' ? 'Complemento de pago' : ($invoice->es_global ? 'Factura global' : 'Factura') }} {{ $invoice->serie }}-{{ $invoice->folio }}</h2>
@if($invoice->status === 'cancelada')
<p><span class="badge">CANCELADA{{ $invoice->cancel_motivo ? ' · motivo '.$invoice->cancel_motivo : '' }}</span></p>
@if($invoice->uuid)<p>UUID: <strong>{{ $invoice->uuid }}</strong></p>@endif
@elseif($invoice->isTimbrada())
<p>UUID: <strong>{{ $invoice->uuid }}</strong></p>
@else
<p><span class="badge">PENDIENTE DE TIMBRAR — sin validez fiscal</span></p>
@endif
<p>Fecha: {{ $invoice->fecha->format('d/m/Y H:i') }} · Método: {{ $invoice->metodo_pago }} · Forma: {{ $invoice->forma_pago ?? '—' }}</p>
<p><strong>Receptor:</strong> {{ $invoice->receptor_nombre }} · RFC {{ $invoice->receptor_rfc }} ·
Régimen {{ $invoice->receptor_regimen }} · CP {{ $invoice->receptor_cp }} · Uso {{ $invoice->uso_cfdi }}</p>

@if($invoice->tipo === 'P')
<table>
<tr><th>Documento</th><th>Fecha de pago</th><th>Forma</th><th class="num">Parcialidad</th><th class="num">Saldo anterior</th><th class="num">Pagado</th><th class="num">Saldo insoluto</th></tr>
@foreach($invoice->payments as $payment)
@foreach($payment->documents as $doc)
<tr>
<td>{{ $doc->serie }}-{{ $doc->folio }} {{ $doc->uuid_documento ?? '(pendiente de timbrar)' }}</td>
<td>{{ $payment->fecha_pago?->format('d/m/Y') }}</td>
<td>{{ $payment->forma_pago }}</td>
<td class="num">{{ $doc->num_parcialidad }}</td>
<td class="num">${{ number_format($doc->imp_saldo_ant, 2) }}</td>
<td class="num">${{ number_format($doc->imp_pagado, 2) }}</td>
<td class="num">${{ number_format($doc->imp_saldo_insoluto, 2) }}</td>
</tr>
@endforeach
@endforeach
</table>
@else
<table>
<tr><th>Clave SAT</th><th>Descripción</th><th class="num">Cant.</th><th class="num">Valor unitario</th><th class="num">Importe</th><th class="num">IVA</th></tr>
@foreach($invoice->items as $item)
<tr>
<td>{{ $item->clave_prod_serv }}</td>
<td>{{ $item->descripcion }}</td>
<td class="num">{{ rtrim(rtrim(number_format($item->cantidad, 4), '0'), '.') }} {{ $item->clave_unidad }}</td>
<td class="num">${{ rtrim(rtrim(number_format($item->valor_unitario, 6), '0'), '.') }}</td>
<td class="num">${{ number_format($item->importe, 2) }}</td>
<td class="num">{{ $item->objeto_imp === '02' ? rtrim(rtrim(number_format($item->tax_rate * 100, 2), '0'), '.').'%' : 'Objeto '.$item->objeto_imp }} ${{ number_format($item->tax_importe, 2) }}</td>
</tr>
@endforeach
</table>
<p style="text-align:right">
Subtotal: ${{ number_format($invoice->subtotal, 2) }}<br>
IVA trasladado: ${{ number_format($invoice->total_impuestos_trasladados, 2) }}<br>
<strong>Total: ${{ number_format($invoice->total, 2) }} MXN</strong>
</p>
@endif
</body>
</html>
