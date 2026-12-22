<?php

namespace App\Services\Cfdi\Pac;

use App\Models\CfdiInvoice;

/** Sin PAC contratado: no timbra, no inventa UUID, deja pendiente. */
class SimulatedPacDriver implements PacDriver
{
    public function stamp(CfdiInvoice $invoice, string $xml): array
    {
        return [
            'status' => 'pendiente_timbrar',
            'uuid' => null,
            'xml_timbrado' => null,
            'response' => ['driver' => 'simulado', 'mensaje' => 'PAC no configurado: factura pendiente de timbrar'],
            'error' => null,
        ];
    }

    public function cancel(CfdiInvoice $invoice, string $motivo, ?string $folioSustitucion): array
    {
        return [
            'status' => $invoice->isTimbrada() ? 'error' : 'cancelada',
            'response' => ['driver' => 'simulado'],
            'error' => $invoice->isTimbrada()
                ? 'La factura está timbrada: la cancelación ante el SAT requiere PAC configurado'
                : null,
        ];
    }
}
