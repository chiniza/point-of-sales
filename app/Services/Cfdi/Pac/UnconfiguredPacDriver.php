<?php

namespace App\Services\Cfdi\Pac;

use App\Models\CfdiInvoice;

/**
 * Esqueleto para PAC reales (FacturAPI / Finkok / TI Sin Problemas).
 * Mientras no haya credenciales en variables de entorno, no llama a
 * ningún servicio y reporta el pendiente. Al contratar el PAC se
 * implementa aquí la llamada HTTP de ese proveedor (ver
 * docs/tmhc-mexico.md, sección Facturación CFDI).
 */
class UnconfiguredPacDriver implements PacDriver
{
    public function __construct(private string $name) {}

    private function configured(): bool
    {
        $cfg = config("cfdi.pac.{$this->name}", []);

        return collect($cfg)->filter(fn ($v) => filled($v))->isNotEmpty()
            && collect($cfg)->every(fn ($v) => filled($v));
    }

    public function stamp(CfdiInvoice $invoice, string $xml): array
    {
        return [
            'status' => $this->configured() ? 'error' : 'pendiente_timbrar',
            'uuid' => null,
            'xml_timbrado' => null,
            'response' => ['driver' => $this->name],
            'error' => $this->configured()
                ? "Driver {$this->name}: credenciales presentes pero la integración HTTP aún no se implementa"
                : "PAC {$this->name} sin credenciales: factura pendiente de timbrar",
        ];
    }

    public function cancel(CfdiInvoice $invoice, string $motivo, ?string $folioSustitucion): array
    {
        return [
            'status' => 'error',
            'response' => ['driver' => $this->name],
            'error' => "Cancelación ante el SAT requiere PAC {$this->name} configurado e integrado",
        ];
    }
}
