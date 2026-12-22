<?php

namespace Database\Seeders;

use App\Models\Customer;
use Illuminate\Database\Seeder;

/**
 * Cliente "Venta a Público" con datos fiscales SAT para factura global:
 * RFC genérico XAXX010101000, PÚBLICO EN GENERAL, régimen 616, uso S01.
 * Idempotente: se puede correr en cada despliegue sin duplicar.
 */
class VentaPublicoSeeder extends Seeder
{
    public function run(): void
    {
        Customer::updateOrCreate(
            ['rfc' => 'XAXX010101000'],
            [
                'name' => 'Venta a Público',
                'razon_social' => 'PÚBLICO EN GENERAL',
                'regimen_fiscal' => '616',
                'uso_cfdi' => 'S01',
                // CP de Vista Hermosa (Canadá 206, 64620), sucursal principal.
                'codigo_postal_fiscal' => '64620',
            ]
        );
    }
}
