<?php

namespace Tests\Feature\Imports;

use App\Imports\ProductsImport;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class ProductsImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_importa_csv_sin_duplicar_y_un_error_no_tumba_el_lote(): void
    {
        $main = Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true]);
        $branch = Warehouse::create(['code' => 'CO', 'name' => 'Contry', 'type' => 'branch', 'is_active' => true]);
        $csv = tempnam(sys_get_temp_dir(), 'productos').'.csv';
        file_put_contents($csv, implode("\n", [
            'codigo_barras,sku,nombre,descripcion,categoria,precio_compra,precio_venta,existencia,existencia_minima,existencia_maxima,tipo_iva,tasa_iva,clave_sat_producto_servicio,clave_sat_unidad,objeto_impuesto_sat',
            'ANC-001M,ANC-001M,Andadera,Marca: Carre,Auxiliares,0,599,12,2,0,inclusive,16,01010101,H87,02',
            '7502269730818,ANC-002,Andadera con ruedas,Marca: Carre,Auxiliares,0,570,12,2,0,inclusive,16,01010101,H87,02',
            // SKU duplicado con otro barcode: esta fila falla, las demás entran.
            'OTRO-BARCODE,ANC-001M,Duplicado,Marca: Carre,Auxiliares,0,100,1,0,0,inclusive,16,01010101,H87,02',
        ]));

        $import = new ProductsImport;
        Excel::import($import, $csv);

        $this->assertSame(2, Product::count());
        $this->assertSame(2, $import->getRowCount());
        $this->assertCount(1, $import->getErrors());

        // Stock operativo en almacén principal, no solo el agregado.
        $this->assertSame(12, (int) ProductWarehouse::where('warehouse_id', $main->id)->where('product_id', Product::where('barcode', 'ANC-001M')->value('id'))->value('stock'));
        $this->assertSame(12, (int) Product::where('barcode', 'ANC-001M')->value('stock'));

        // Stock en otra sucursal no se pisa; el agregado suma ambas.
        $product = Product::where('barcode', 'ANC-001M')->first();
        ProductWarehouse::create(['product_id' => $product->id, 'warehouse_id' => $branch->id, 'stock' => 5]);

        // Reimportar el mismo archivo actualiza, no duplica ni truena.
        $import2 = new ProductsImport;
        Excel::import($import2, $csv);
        $this->assertSame(2, Product::count());
        $this->assertSame(2, ProductWarehouse::where('warehouse_id', $main->id)->count());
        $this->assertSame(17, (int) Product::where('barcode', 'ANC-001M')->value('stock'));
    }
}
