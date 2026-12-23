<?php

namespace App\Services\Cfdi\Pac;

class PacManager
{
    public function driver(): PacDriver
    {
        return match ($this->driverName()) {
            'simulado' => new SimulatedPacDriver,
            'fake' => new FakePacDriver,
            // Driver desconocido (typo en CFDI_PAC_DRIVER) NO cae a
            // simulado en silencio: reporta el pendiente explícito.
            default => new UnconfiguredPacDriver($this->driverName()),
        };
    }

    public function driverName(): string
    {
        return strtolower(trim((string) config('cfdi.pac.driver', 'simulado'))) ?: 'simulado';
    }

    /**
     * Único pendiente explícito del módulo CFDI: contratar el PAC e
     * implementar su llamada HTTP en UnconfiguredPacDriver. Mientras
     * tanto todo CFDI nace pendiente_timbrar, sin UUID inventado.
     */
    public function pacPendiente(): bool
    {
        // Fake solo prueba contrato; PAC real sigue pendiente.
        return true;
    }
}
