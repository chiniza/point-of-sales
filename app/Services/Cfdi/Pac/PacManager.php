<?php

namespace App\Services\Cfdi\Pac;

class PacManager
{
    public function driver(): PacDriver
    {
        $name = (string) config('cfdi.pac.driver', 'simulado');

        return match ($name) {
            'facturapi', 'finkok', 'ti_sin_problemas' => new UnconfiguredPacDriver($name),
            default => new SimulatedPacDriver,
        };
    }

    public function driverName(): string
    {
        return (string) config('cfdi.pac.driver', 'simulado');
    }
}
