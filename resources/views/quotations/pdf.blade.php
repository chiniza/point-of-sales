<!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8">
<style>body{font-family:DejaVu Sans,sans-serif;font-size:12px;color:#1e293b}h1{font-size:18px;margin:0}table{width:100%;border-collapse:collapse;margin-top:16px}th,td{border-bottom:1px solid #e2e8f0;padding:6px;text-align:left}.r{text-align:right}.tot{font-weight:bold;font-size:14px}</style>
</head><body>
<h1>{{ $storeName }}</h1>
<p>{{ $storeAddress }} {{ $storePhone }}</p>
<h2>Cotización {{ $quotation->folio }}</h2>
<p>Cliente: {{ $quotation->customer?->name ?? 'Venta a Público' }}<br>
Fecha: {{ $quotation->created_at->format('d/m/Y') }} ·
Vigencia: {{ $quotation->valid_until?->format('d/m/Y') ?? '—' }} ·
Estado: {{ ucfirst($quotation->effective_status) }}</p>
<table><thead><tr><th>Producto</th><th class="r">Cant.</th><th class="r">Precio</th><th class="r">Importe</th></tr></thead>
<tbody>@foreach($quotation->items as $item)
<tr><td>{{ $item->description }}</td><td class="r">{{ $item->qty }}</td>
<td class="r">${{ number_format($item->unit_price) }}</td><td class="r">${{ number_format($item->line_total) }}</td></tr>
@endforeach</tbody></table>
<p class="r">Subtotal: ${{ number_format($quotation->subtotal) }}<br>
IVA: ${{ number_format($quotation->tax_total) }}<br>
@if($quotation->discount)Descuento: -${{ number_format($quotation->discount) }}<br>@endif
<span class="tot">Total: ${{ number_format($quotation->total) }}</span></p>
@if($quotation->note)<p>{{ $quotation->note }}</p>@endif
<p>Precios con IVA incluido. Cotización válida hasta la fecha indicada.</p>
</body></html>
