<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ $ticket['title'] }}</title>
@php $paperWidth = ($ticket['format']['paper_size'] ?? '80mm') === '58mm' ? '58mm' : '80mm'; @endphp
<style>
    * { box-sizing: border-box; }
    body { font-family: "Courier New", monospace; font-size: 13px; color: #111; margin: 0; background: #f1f5f9; }
    .ticket { width: {{ $paperWidth }}; margin: 12px auto; background: #fff; padding: 6mm 4mm; }
    .ticket img.logo { display: block; max-width: 55%; max-height: 18mm; margin: 0 auto 4px; object-fit: contain; }
    .ticket pre { margin: 0; white-space: pre-wrap; word-break: break-word; font: inherit; }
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
    'printerMode' => $ticket['printer_mode'],
    'ticketText' => $ticket['text'],
    'autoCut' => $ticket['format']['auto_cut'] ?? true,
    'openDrawer' => ($ticket['format']['open_drawer'] ?? 'cash') === 'always',
    'paperWidth' => $paperWidth,
])
<div class="ticket">
    @if($ticket['logo_url'])<img class="logo" src="{{ $ticket['logo_url'] }}" alt="">@endif
    <pre>{{ $ticket['text'] }}</pre>
</div>
</body>
</html>
