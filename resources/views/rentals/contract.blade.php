<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #1e293b; }
    .head { border-bottom: 3px solid #0053E2; padding-bottom: 10px; }
    .store { font-size: 20px; font-weight: bold; color: #0053E2; margin: 0; }
    .branch { color: #FF7700; font-weight: bold; }
    .muted { color: #64748b; font-size: 11px; }
    table { width: 100%; border-collapse: collapse; margin-top: 14px; }
    td, th { padding: 6px 8px; border-bottom: 1px solid #e2e8f0; text-align: left; vertical-align: top; }
    th { background: #0053E2; color: #fff; font-size: 11px; }
    .r { text-align: right; }
    .terms { margin-top: 16px; font-size: 11px; line-height: 1.5; }
    .sign { margin-top: 48px; width: 100%; }
    .sign td { border: none; width: 50%; padding-right: 32px; }
    .line { border-top: 1px solid #334155; padding-top: 6px; }
</style>
</head>
<body>
<div class="head">
    <p class="store">Tienda Médica Health Care</p>
    <p class="branch">Vista Hermosa · Contry — Monterrey, N.L.</p>
    <p class="muted">Contrato de renta de equipo médico · Folio <strong>{{ $rental->folio }}</strong> · {{ $rental->created_at->format('d/m/Y') }}</p>
</div>

<table>
    <tr><th colspan="2">Cliente</th><th colspan="2">Equipo rentado</th></tr>
    <tr>
        <td><strong>{{ $rental->customer->name }}</strong><br>
            Tel: {{ $rental->customer->no_telp ?? '—' }}<br>
            {{ $rental->customer->address ?? '' }}<br>
            RFC: {{ $rental->customer->rfc ?? '—' }}</td>
        <td></td>
        <td><strong>{{ $rental->unit->product->title }}</strong><br>
            Serie: <strong>{{ $rental->unit->serial_number }}</strong><br>
            Sucursal de salida: {{ $rental->warehouseOut->name }}<br>
            Estado al entregar: {{ $rental->unit->condition_notes ?? 'Bueno' }}</td>
        <td></td>
    </tr>
</table>

<table>
    <tr><th>Concepto</th><th>Detalle</th><th class="r">Importe</th></tr>
    <tr><td>Periodo de renta</td><td>{{ $rental->starts_at->format('d/m/Y H:i') }} → {{ $rental->due_at->format('d/m/Y H:i') }}</td><td class="r"></td></tr>
    <tr><td>Tarifa</td><td>${{ number_format($rental->rate_amount, 2) }} por {{ $rental->rate_type }} × {{ $rental->periods }}</td><td class="r">${{ number_format($rental->rent_total, 2) }}</td></tr>
    <tr><td>Depósito en garantía</td><td>Reembolsable al devolver sin daño ni atraso</td><td class="r">${{ number_format($rental->deposit_amount, 2) }}</td></tr>
    <tr><td><strong>Total al entregar</strong></td><td></td><td class="r"><strong>${{ number_format($rental->rent_total + $rental->deposit_amount, 2) }}</strong></td></tr>
    <tr><td>Cargo por día de atraso</td><td>Por cada día o fracción después del vencimiento</td><td class="r">${{ number_format($rental->late_fee_per_day, 2) }}</td></tr>
    @if($rental->status === 'devuelta')
    <tr><td>Devolución</td><td>{{ $rental->returned_at->format('d/m/Y H:i') }} en {{ $rental->warehouseReturn->name ?? '—' }} · {{ $rental->late_days }} día(s) de atraso</td><td class="r"></td></tr>
    <tr><td>Cargo por atraso</td><td></td><td class="r">${{ number_format($rental->late_fee, 2) }}</td></tr>
    <tr><td>Cargo por daño</td><td>{{ $rental->return_condition ?? '' }}</td><td class="r">${{ number_format($rental->damage_charge, 2) }}</td></tr>
    <tr><td><strong>Depósito a regresar</strong></td><td></td><td class="r"><strong>${{ number_format($rental->deposit_returned, 2) }}</strong></td></tr>
    @endif
</table>

<div class="terms">
    <strong>Términos.</strong> El cliente recibe el equipo en el estado indicado y se obliga a devolverlo en la fecha
    pactada, en cualquiera de nuestras sucursales, en las mismas condiciones. El depósito garantiza daños, faltantes
    y cargos por atraso; si los cargos superan el depósito, el cliente pagará la diferencia. El equipo es propiedad
    de Tienda Médica Health Care y no puede venderse, empeñarse ni subarrendarse. La renta no incluye consumibles
    salvo que se indique por escrito.
    @if($rental->notes)<br><strong>Notas:</strong> {{ $rental->notes }}@endif
</div>

<table class="sign">
    <tr>
        <td><div class="line">Firma del cliente<br><span class="muted">{{ $rental->customer->name }}</span></div></td>
        <td><div class="line">Por Tienda Médica Health Care<br><span class="muted">{{ $rental->creator->name ?? '' }}</span></div></td>
    </tr>
</table>
</body>
</html>
