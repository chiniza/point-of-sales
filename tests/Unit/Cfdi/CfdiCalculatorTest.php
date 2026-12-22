<?php

namespace Tests\Unit\Cfdi;

use App\Services\Cfdi\CfdiCalculator;
use PHPUnit\Framework\TestCase;

class CfdiCalculatorTest extends TestCase
{
    public function test_desglose_a_centavos_sin_cambiar_total(): void
    {
        $calc = (new CfdiCalculator)->calculate([
            ['clave_prod_serv' => '01010101', 'cantidad' => 1, 'clave_unidad' => 'H87',
                'descripcion' => 'Andadera', 'objeto_imp' => '02', 'tax_rate' => 0.16, 'gross' => 599.0],
            ['clave_prod_serv' => '01010101', 'cantidad' => 1, 'clave_unidad' => 'H87',
                'descripcion' => 'Medicamento', 'objeto_imp' => '02', 'tax_rate' => 0.0, 'gross' => 699.0],
        ], 1298.0);

        $this->assertSame(1298.0, $calc['total']);
        $this->assertSame(516.38, $calc['items'][0]['importe']);
        $this->assertSame(82.62, $calc['items'][0]['tax_importe']);
        $this->assertSame(699.0, $calc['items'][1]['importe']);
        $this->assertSame(0.0, $calc['items'][1]['tax_importe']);
    }

    public function test_descuento_global_se_reparte_y_total_cuadra(): void
    {
        $calc = (new CfdiCalculator)->calculate([
            ['clave_prod_serv' => '01010101', 'cantidad' => 2, 'clave_unidad' => 'H87',
                'descripcion' => 'A', 'objeto_imp' => '02', 'tax_rate' => 0.16, 'gross' => 200.0],
            ['clave_prod_serv' => '01010101', 'cantidad' => 1, 'clave_unidad' => 'H87',
                'descripcion' => 'B', 'objeto_imp' => '02', 'tax_rate' => 0.16, 'gross' => 100.0],
        ], 270.0); // descuento de $30 a nivel venta

        $this->assertSame(270.0, $calc['total']);
    }
}
