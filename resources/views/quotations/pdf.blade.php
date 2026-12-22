<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #1e293b; margin: 0; }
    .head { border-bottom: 3px solid #0053E2; padding-bottom: 10px; }
    .head table { width: 100%; border-collapse: collapse; }
    .store { font-size: 20px; font-weight: bold; color: #0053E2; margin: 0; }
    .branch { color: #FF7700; font-weight: bold; }
    .muted { color: #64748b; font-size: 11px; }
    .doc { text-align: right; }
    .doc .title { font-size: 16px; font-weight: bold; margin: 0; }
    .doc .folio { color: #0053E2; font-weight: bold; }
    .meta { width: 100%; border-collapse: collapse; margin-top: 14px; }
    .meta td { vertical-align: top; padding: 0 12px 0 0; }
    .meta .label { color: #64748b; font-size: 10px; text-transform: uppercase; letter-spacing: .04em; }
    table.items { width: 100%; border-collapse: collapse; margin-top: 16px; }
    table.items th { background: #0053E2; color: #fff; padding: 7px 8px; text-align: left; font-size: 11px; }
    table.items td { border-bottom: 1px solid #e2e8f0; padding: 7px 8px; }
    .r { text-align: right; }
    .c { text-align: center; }
    .totals { width: 260px; margin-left: auto; margin-top: 12px; border-collapse: collapse; }
    .totals td { padding: 4px 8px; }
    .totals .grand td { border-top: 2px solid #0053E2; font-size: 15px; font-weight: bold; color: #0053E2; padding-top: 8px; }
    .note { margin-top: 16px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px 12px; }
    .foot { margin-top: 22px; border-top: 1px solid #e2e8f0; padding-top: 8px; color: #64748b; font-size: 11px; }
    .status { display: inline-block; padding: 2px 10px; border-radius: 999px; background: #e0ebfd; color: #0053E2; font-weight: bold; font-size: 11px; }
</style>
</head>
<body>
@php
    $money = fn ($v) => '$'.number_format((float) $v, 2, '.', ',');
    $statusLabels = ['borrador' => 'Borrador', 'enviada' => 'Enviada', 'aceptada' => 'Aceptada', 'vencida' => 'Vencida', 'convertida' => 'Convertida a venta'];
@endphp

<div class="head">
    <table><tr>
        <td>
            <p class="store">{{ $storeName }}</p>
            @if (! empty($branchName))<div class="branch">Sucursal {{ $branchName }}</div>@endif
            @if (! empty($storeAddress) || ! empty($storePhone))
                <div class="muted">{{ $storeAddress }}@if (! empty($storeAddress) && ! empty($storePhone)) · @endif{{ $storePhone }}</div>
            @endif
        </td>
        <td class="doc">
            <p class="title">Cotización</p>
            <div class="folio">{{ $quotation->folio }}</div>
            <div class="muted">{{ $quotation->created_at->format('d/m/Y') }}</div>
            <div style="margin-top:6px"><span class="status">{{ $statusLabels[$quotation->effective_status] ?? ucfirst($quotation->effective_status) }}</span></div>
        </td>
    </tr></table>
</div>

<table class="meta"><tr>
    <td style="width:45%">
        <div class="label">Cliente</div>
        <strong>{{ $quotation->customer?->name ?? 'Venta a Público' }}</strong>
        @if ($quotation->customer?->rfc)<div class="muted">RFC: {{ $quotation->customer->rfc }}</div>@endif
        @if ($quotation->customer?->no_telp)<div class="muted">Tel: {{ $quotation->customer->no_telp }}</div>@endif
        @if ($quotation->customer?->address)<div class="muted">{{ $quotation->customer->address }}</div>@endif
    </td>
    <td>
        <div class="label">Vigencia</div>
        <strong>{{ $quotation->valid_until?->format('d/m/Y') ?? '—' }}</strong>
        @if ($quotation->valid_until)
            <div class="muted">
                @if ($quotation->effective_status === 'vencida')
                    Venció el {{ $quotation->valid_until->format('d/m/Y') }}
                @else
                    Válida hasta el {{ $quotation->valid_until->format('d/m/Y') }} inclusive
                @endif
            </div>
        @endif
    </td>
    <td>
        <div class="label">Atendió</div>
        {{ $quotation->creator?->name ?? '—' }}
        @if ($quotation->priceList)<div class="muted">Lista: {{ $quotation->priceList->name }}</div>@endif
    </td>
</tr></table>

<table class="items">
    <thead><tr>
        <th>Producto</th>
        <th class="c" style="width:60px">Cant.</th>
        <th class="r" style="width:110px">Precio unit.</th>
        <th class="c" style="width:60px">IVA</th>
        <th class="r" style="width:110px">Importe</th>
    </tr></thead>
    <tbody>
    @foreach ($quotation->items as $item)
        <tr>
            <td>{{ $item->description }}</td>
            <td class="c">{{ $item->qty }}</td>
            <td class="r">{{ $money($item->unit_price) }}</td>
            <td class="c">{{ rtrim(rtrim(number_format((float) $item->tax_rate, 2), '0'), '.') }}%</td>
            <td class="r">{{ $money($item->line_total) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<table class="totals">
    <tr><td>Subtotal</td><td class="r">{{ $money($quotation->subtotal) }}</td></tr>
    <tr><td>IVA</td><td class="r">{{ $money($quotation->tax_total) }}</td></tr>
    @if ($quotation->discount)
        <tr><td>Descuento</td><td class="r">-{{ $money($quotation->discount) }}</td></tr>
    @endif
    <tr class="grand"><td>Total</td><td class="r">{{ $money($quotation->total) }}</td></tr>
</table>

@if ($quotation->note)
    <div class="note"><strong>Nota:</strong> {{ $quotation->note }}</div>
@endif

<div class="foot">
    Precios en pesos mexicanos, con IVA incluido.
    @if ($quotation->valid_until)
        Esta cotización es válida hasta el {{ $quotation->valid_until->format('d/m/Y') }}; después de esa fecha los precios pueden cambiar.
    @endif
    No es un comprobante de pago.
</div>
</body>
</html>
