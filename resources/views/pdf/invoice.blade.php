@php
    $fontFamily = "'Inter', 'Helvetica', 'Arial', sans-serif";
@endphp
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <style>
        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: 400;
            src: url("{{ public_path('inter/Inter_24pt-Regular.ttf') }}") format('truetype')
        }

        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: 500;
            src: url("{{ public_path('inter/Inter_24pt-Medium.ttf') }}") format('truetype')
        }

        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: 600;
            src: url("{{ public_path('inter/Inter_24pt-SemiBold.ttf') }}") format('truetype')
        }

        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: 700;
            src: url("{{ public_path('inter/Inter_24pt-Bold.ttf') }}") format('truetype')
        }

        * {
            box-sizing: border-box
        }

        body {
            font-family: {{ $fontFamily }};
            margin: 0;
            padding: 24px;
            color: #0f172a
        }

        .header {
            margin-bottom: 5px
        }

        .store {
            display: flex;
            gap: 12px
        }

        .logo {
            width: 52px;
            height: 52px;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden
        }

        .logo img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain
        }

        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            background: #e0f2fe;
            color: #0284c7
        }

        .qty {
            text-align: center;
            vertical-align: middle
        }

        table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0 10px;
            margin-top: 5px
        }

        th.produk,
        td.produk {
            text-align: left
        }

        thead th {
            background: #4aa377;
            color: #fff;
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            padding: 12px 14px;
            border: none
        }

        thead th:first-child {
            border-radius: 7px 0 0 7px
        }

        thead th:last-child {
            border-radius: 0 7px 7px 0
        }

        tbody td {
            background: #f7f7f7
        }

        tbody tr td:first-child {
            border-radius: 8px 0 0 8px
        }

        tbody tr td:last-child {
            border-radius: 0 8px 8px 0
        }

        tbody tr:nth-child(even) td {
            background: #e6f3ec
        }

        tbody td {
            padding: 7px 14px 10px 14px;
            /* atas | kanan | bawah | kiri */
            font-size: 13px;
            font-weight: 600;
            border: none
        }

        .right {
            text-align: right
        }

        .footer {
            margin-top: 20px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 12px
        }

        .barcode {
            text-align: center
        }

        .barcode img {
            height: 28px
        }
    </style>

</head>

<body>
    <table class="header" style="width:100%; table-layout:fixed;">
        <td style="width:60%; vertical-align:top;">
            <div class="store">
                <div class="logo" style="width:60px;height:60px;">
                    @if ($store['logo_data'])
                        <img src="{{ $store['logo_data'] }}" alt="{{ $store['name'] }}">
                    @elseif($store['logo'])
                        <img src="{{ $store['logo'] }}" alt="{{ $store['name'] }}">
                    @else
                        <strong>{{ substr($store['name'], 0, 2) }}</strong>
                    @endif
                </div>
                <div>
                    <h2 style="margin:0;">{{ $store['name'] }}</h2>
                    @if ($store['address'])
                        <div style="font-size:12px;color:#475569; margin-top:2px;">{{ $store['address'] }}</div>
                    @endif
                    <div style="font-size:12px;color:#475569; margin-top:2px;">
                        {{ $store['phone'] ? 'Tel: ' . $store['phone'] . ' • ' : '' }}{{ $store['email'] }}
                    </div>
                </div>
            </div>
        </td>
        <td style="width:40%; vertical-align:middle; text-align:right;">
            <div class="badge">REMISIÓN</div>
            <div style="font-size:25px;font-weight:700; margin-top:8px;">{{ $transaction->invoice }}</div>
            <div style="font-size:12px;color:#475569; margin-top:6px;">
                {{ \Carbon\Carbon::parse($transaction->created_at)->format('d M Y H:i') }}
            </div>
        </td>
    </table>

    <table style="width:100%; margin-top:12px; table-layout:fixed;">
        <tr>
            <td style="width:50%; vertical-align:top; font-size:13px;">
                <div style="color:#64748b;font-weight:600;">Cliente</div>
                <div style="font-weight:700; margin-top:2px;">{{ $transaction->customer->name ?? 'Venta a Público' }}</div>
                @if ($transaction->customer?->no_telp)
                    <div style="color:#475569; margin-top:2px;">{{ $transaction->customer->no_telp }}</div>
                @endif
                @if ($transaction->customer)
                    <div style="color:#475569; margin-top:2px; font-size:12px;">
                        {{ $transaction->customer->village_name ?? '' }}

                        @if ($transaction->customer->regency_name)
                            , {{ $transaction->customer->regency_name }}
                        @endif
                        @if ($transaction->customer->province_name)
                            , {{ $transaction->customer->province_name }}
                        @endif
                    </div>
                @endif
            </td>
            <td style="width:50%; vertical-align:top; font-size:13px; text-align:right;">
                <div style="color:#64748b;font-weight:600;">Cajero</div>
                <div style="font-weight:700; margin-top:2px;">{{ $transaction->cashier->name ?? '-' }}</div>
                <div style="margin-top:6px;">
                    @php $estadoPago = $transaction->payment_status?->value ?? $transaction->payment_status; @endphp
                    <div><strong>Estado:</strong> {{ ['paid' => 'Pagado', 'pending' => 'Pendiente', 'unpaid' => 'Sin pagar', 'partial' => 'Parcial', 'failed' => 'Fallido', 'expired' => 'Vencido', 'overdue' => 'Vencido'][$estadoPago] ?? $estadoPago }}</div>
                    <div><strong>Método:</strong> {{ $transaction->payment_method }}</div>
                    @if ($transaction->receivable && $transaction->receivable->due_date)
                        <div><strong>Vencimiento:</strong> {{ $transaction->receivable->due_date }}</div>
                    @endif
                </div>
            </td>
        </tr>
    </table>

    <table>
        <thead>
            <tr>
                <th class="produk">Producto</th>
                <th class="qty">Cant.</th>
                <th class="right">Precio</th>
                <th class="right">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($transaction->details as $index => $detail)
                <tr style="background: {{ $index % 2 === 0 ? '#f8fafc' : '#fff' }};">
                    <td>
                        {{ $detail->product->title ?? 'Producto' }}
                        @if ($detail->discount_total > 0 && ($detail->pricing_group_label || $detail->pricing_rule_name))
                            <div style="font-size:11px;color:#e11d48; margin-top:2px;">
                                Promo: {{ $detail->pricing_group_label ?: $detail->pricing_rule_name }}
                            </div>
                        @endif
                        @if ($detail->modifiers?->isNotEmpty())
                            @foreach ($detail->modifiers as $modifier)
                                <div style="font-size: 10px; color: #6b7280; padding-left: 8px;">
                                    + {{ $modifier->name }}@if ((int) $modifier->price_delta !== 0) ({{ (int) $modifier->price_delta > 0 ? '+' : '-' }}$ {{ number_format(abs((int) $modifier->price_delta), 0, '.', ',') }})@endif
                                </div>
                            @endforeach
                        @endif
                        @if ($detail->note)
                            <div style="font-size: 10px; color: #6b7280; font-style: italic; padding-left: 8px;">
                                Nota: {{ $detail->note }}
                            </div>
                        @endif
                    </td>
                    <td class="qty">{{ $detail->qty }}</td>
                    <td class="right">
                        @if ($detail->discount_total > 0 && $detail->base_unit_price > $detail->unit_price)
                            <div style="font-size:11px;color:#94a3b8;text-decoration:line-through;">
                                {{ number_format($detail->base_unit_price, 0, '.', ',') }}
                            </div>
                        @endif
                        {{ number_format($detail->unit_price ?: ($detail->price / max(1, $detail->qty)), 0, '.', ',') }}
                    </td>
                    <td class="right">{{ number_format($detail->price, 0, '.', ',') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @php
        $promoDiscount = $transaction->details->sum('discount_total');
        $discount = $transaction->discount ?? 0;
        $voucherDiscount = $transaction->customer_voucher_discount ?? 0;
        $loyaltyDiscount = $transaction->loyalty_discount_total ?? 0;
        $shipping = $transaction->shipping_cost ?? 0;
        $grandTotal = $transaction->grand_total ?? 0;
        $subtotal = $grandTotal + $discount - $shipping + $promoDiscount + $voucherDiscount + $loyaltyDiscount;
    @endphp

    <table style="width:100%; margin-top:8px;">
        <tr>
            <td style="width:55%"></td>
            <td style="width:45%;">
                <table style="width:100%; border-collapse:separate; border-spacing:0 6px; font-size:12px;">
                    <tr>
                        <td style="color:#475569;">Subtotal</td>
                        <td class="right" style="font-weight:600;">
                            {{ number_format($subtotal, 0, '.', ',') }}
                        </td>
                    </tr>
                    <tr>
                        <td style="color:#475569;">Promoción automática</td>
                        <td class="right" style="font-weight:600;">
                            - {{ number_format($promoDiscount, 0, '.', ',') }}
                        </td>
                    </tr>
                    <tr>
                        <td style="color:#475569;">Descuento manual</td>
                        <td class="right" style="font-weight:600;">
                            - {{ number_format($discount, 0, '.', ',') }}
                        </td>
                    </tr>
                    @if ($voucherDiscount > 0)
                        <tr>
                            <td style="color:#475569;">Vale cliente</td>
                            <td class="right" style="font-weight:600;">
                                - {{ number_format($voucherDiscount, 0, '.', ',') }}
                            </td>
                        </tr>
                    @endif
                    @if ($loyaltyDiscount > 0)
                        <tr>
                            <td style="color:#475569;">Puntos canjeados</td>
                            <td class="right" style="font-weight:600;">
                                - {{ number_format($loyaltyDiscount, 0, '.', ',') }}
                            </td>
                        </tr>
                    @endif
                    <tr>
                        <td style="color:#475569;">Envío</td>
                        <td class="right" style="font-weight:600;">
                            + {{ number_format($shipping, 0, '.', ',') }}
                        </td>
                    </tr>
                    @if (($transaction->tax_total ?? 0) > 0)
                        <tr>
                            <td style="color:#475569;">IVA {{ number_format($transaction->tax_rate ?? 11, 0) }}%</td>
                            <td class="right" style="font-weight:600;">
                                + {{ number_format($transaction->tax_total, 0, '.', ',') }}
                            </td>
                        </tr>
                    @endif
                    <tr>
                        <td style="font-weight:700; font-size:13px;">Total</td>
                        <td class="right" style="font-weight:800; font-size:13px;">
                            {{ number_format($grandTotal, 0, '.', ',') }}
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="footer">
        <div class="barcode" style="margin-top: 15px">
            <img src="{{ $barcode }}" alt="barcode">
            <div style="font-size:10px;color:#475569;margin-top: 5px;">{{ $transaction->invoice }}</div>
        </div>
        <div style="font-size:11px;color:#94a3b8; text-align:center; margin-top: 20px;">
            Gracias por su confianza.
        </div>
    </div>
@if(($transaction->order_type ?? null) === 'delivery')
<div style="margin-top:8px;border-top:1px dashed #999;padding-top:6px;font-size:11px">
<strong>Datos de envío — {{ $transaction->delivery_type === 'parcel' ? 'Paquetería' : 'Entrega local' }}</strong><br>
@if($transaction->recipient_name)Recibe: {{ $transaction->recipient_name }}<br>@endif
@if($transaction->recipient_phone)Teléfono: {{ $transaction->recipient_phone }}<br>@endif
@if($transaction->delivery_street){{ $transaction->delivery_street }}<br>@endif
{{ collect([$transaction->delivery_colonia,$transaction->delivery_municipio,$transaction->delivery_estado,$transaction->delivery_cp])->filter()->implode(', ') }}<br>
@if($transaction->courier)Paquetería: {{ $transaction->courier }}<br>@endif
@if($transaction->tracking_number)Guía: {{ $transaction->tracking_number }}<br>@endif
@if(($transaction->delivery_shipping_cost ?? 0) > 0)Costo de envío: ${{ number_format($transaction->delivery_shipping_cost) }} ({{ $transaction->shipping_included_in_total ? 'incluido en el total' : 'no incluido en el total' }})@endif
</div>
@endif
</body>

</html>
