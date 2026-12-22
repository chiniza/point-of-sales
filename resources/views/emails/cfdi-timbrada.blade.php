<p>Hola, {{ $invoice->receptor_nombre }}:</p>
<p>
    Te enviamos tu {{ $invoice->tipo === 'P' ? 'complemento de pago' : 'factura' }}
    <strong>{{ $invoice->serie }}-{{ $invoice->folio }}</strong>
    de {{ $invoice->emisor_nombre }} por
    ${{ number_format($invoice->tipo === 'P' ? ($invoice->payments->sum('monto')) : $invoice->total, 2) }} MXN.
</p>
<p>UUID: <strong>{{ $invoice->uuid }}</strong></p>
<p>Adjuntamos el XML timbrado y la representación en PDF.</p>
<p>Gracias por tu compra.</p>
