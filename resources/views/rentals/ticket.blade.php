<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Ticket de renta {{ $ticket['folio'] }}</title>
@php $paperWidth = (($ticket['format']['paper_size'] ?? '80mm') === '58mm') ? '58mm' : '80mm'; @endphp
<style>
    * { box-sizing: border-box; }
    body { font-family: "Courier New", monospace; font-size: 13px; color: #111; margin: 0; background: #f1f5f9; }
    .toolbar { max-width: {{ $paperWidth }}; margin: 12px auto 0; display: flex; gap: 8px; }
    .toolbar button { flex: 1; padding: 10px; border: 0; border-radius: 8px; background: #0053E2; color: #fff; font-weight: bold; cursor: pointer; }
    .toolbar button.secondary { background: #FF7700; }
    .ticket { width: {{ $paperWidth }}; margin: 12px auto; background: #fff; padding: 6mm 4mm; }
    .center { text-align: center; }
    .store { font-size: 16px; font-weight: bold; }
    .title { font-size: 15px; font-weight: bold; margin: 4px 0; }
    hr { border: 0; border-top: 1px dashed #111; margin: 8px 0; }
    table { width: 100%; border-collapse: collapse; }
    td { padding: 2px 0; vertical-align: top; }
    td.r { text-align: right; white-space: nowrap; }
    .total { font-size: 16px; font-weight: bold; }
    .muted { color: #555; font-size: 12px; }
    @page { size: {{ $paperWidth }} auto; margin: 0; }
    @media print {
        body { background: #fff; }
        .toolbar, #printStatus { display: none !important; }
        .ticket { margin: 0; width: {{ $paperWidth }}; }
    }
</style>
</head>
<body>
@include('tickets._direct', [
    'networkUrl' => $networkUrl,
    'autoPrint' => $autoPrint,
    'printerMode' => $ticket['printer_mode'] ?? 'usb',
    'ticketText' => $ticketText,
    'autoCut' => $ticket['format']['auto_cut'] ?? true,
    'openDrawer' => ($ticket['format']['open_drawer'] ?? 'cash') === 'always',
    'paperWidth' => $paperWidth,
])
<div class="ticket">
    <div class="center">
        @if($ticket['logo_url'] ?? null)<img src="{{ $ticket['logo_url'] }}" alt="" style="max-width:55%;max-height:18mm;object-fit:contain">@endif
        <div class="store">{{ strtoupper($ticket['store_name']) }}</div>
        @if(($ticket['format']['show_branch'] ?? true) && $ticket['branch'])<div>Sucursal: {{ $ticket['branch'] }}</div>@endif
        @if($ticket['header_text'] ?? null)<div class="muted" style="white-space:pre-line">{{ $ticket['header_text'] }}</div>@endif
        @if($ticket['store_address'])<div class="muted">{{ $ticket['store_address'] }}</div>@endif
        @if($ticket['store_phone'])<div class="muted">Tel: {{ $ticket['store_phone'] }}</div>@endif
    </div>
    <hr>
    <div class="center title">{{ $ticket['title'] }}</div>
    <table>
        <tr><td>Folio: <strong>{{ $ticket['folio'] }}</strong></td><td class="r">{{ $ticket['printed_at'] }}</td></tr>
        @if(($ticket['format']['show_seller'] ?? true) && $ticket['cashier'])<tr><td colspan="2">Atendió: {{ $ticket['cashier'] }}</td></tr>@endif
    </table>
    @if($ticket['format']['show_customer'] ?? true)
    <hr>
    <table>
        <tr><td colspan="2">Cliente: <strong>{{ $ticket['customer_name'] }}</strong></td></tr>
        @if($ticket['customer_phone'])<tr><td colspan="2">Tel: {{ $ticket['customer_phone'] }}</td></tr>@endif
        @if($ticket['customer_rfc'])<tr><td colspan="2">RFC: {{ $ticket['customer_rfc'] }}</td></tr>@endif
    </table>
    @endif
    <hr>
    <table>
        <tr><td colspan="2">Equipo: <strong>{{ $ticket['equipment'] }}</strong></td></tr>
        <tr><td colspan="2">Serie: <strong>{{ $ticket['serial_number'] }}</strong></td></tr>
        <tr><td>Entrega</td><td class="r">{{ $ticket['starts_at'] }}</td></tr>
        <tr><td>Devolución pactada</td><td class="r">{{ $ticket['due_at'] }}</td></tr>
        @if($ticket['returned_at'])
        <tr><td>Devuelto{{ $ticket['branch_return'] ? ' en '.$ticket['branch_return'] : '' }}</td><td class="r">{{ $ticket['returned_at'] }}</td></tr>
        @endif
    </table>
    @if($ticket['format']['show_rental'] ?? true)
    <hr>
    <table>
        <tr>
            <td>Renta ({{ $ticket['periods'] }} x {{ ['dia' => 'día', 'semana' => 'semana', 'mes' => 'mes'][$ticket['rate_type']] ?? $ticket['rate_type'] }} ${{ number_format($ticket['rate_amount'], 2) }})</td>
            <td class="r">${{ number_format($ticket['rent_total'], 2) }}</td>
        </tr>
        <tr><td>Depósito en garantía</td><td class="r">${{ number_format($ticket['deposit_amount'], 2) }}</td></tr>
        @if($ticket['status'] === 'devuelta')
        <tr><td>Mora ({{ $ticket['late_days'] }} día(s))</td><td class="r">${{ number_format($ticket['late_fee'], 2) }}</td></tr>
        <tr><td>Cargo por daño</td><td class="r">${{ number_format($ticket['damage_charge'], 2) }}</td></tr>
        @if($ticket['return_condition'])<tr><td colspan="2" class="muted">Estado: {{ $ticket['return_condition'] }}</td></tr>@endif
        <tr><td>Depósito a regresar</td><td class="r">${{ number_format($ticket['deposit_returned'] ?? 0, 2) }}</td></tr>
        @else
        <tr><td>Mora por día de atraso</td><td class="r">${{ number_format($ticket['late_fee_per_day'], 2) }}</td></tr>
        @endif
    </table>
    @endif
    <hr>
    <table>
        <tr class="total"><td>{{ $ticket['total_label'] }}</td><td class="r">${{ number_format($ticket['total'], 2) }}</td></tr>
    </table>
    <hr>
    @if($ticket['notes'])<div class="muted">Notas: {{ $ticket['notes'] }}</div>@endif
    @if($ticket['footer_text'] ?? null)<div class="center muted" style="white-space:pre-line">{{ $ticket['footer_text'] }}</div>@endif
    <div class="center muted">Conserve este ticket para la<br>devolución del equipo. ¡Gracias!</div>
</div>
</body>
</html>
