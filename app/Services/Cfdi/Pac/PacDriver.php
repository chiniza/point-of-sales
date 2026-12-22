<?php

namespace App\Services\Cfdi\Pac;

use App\Models\CfdiInvoice;

/**
 * Interfaz de timbrado desacoplada. Resultado:
 * ['status' => 'timbrada'|'pendiente_timbrar'|'error',
 *  'uuid' => ?string, 'xml_timbrado' => ?string,
 *  'response' => array, 'error' => ?string]
 */
interface PacDriver
{
    public function stamp(CfdiInvoice $invoice, string $xml): array;

    /** @return array{status:string,response:array,error:?string} */
    public function cancel(CfdiInvoice $invoice, string $motivo, ?string $folioSustitucion): array;
}
