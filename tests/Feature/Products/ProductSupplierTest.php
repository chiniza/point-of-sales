<?php

namespace Tests\Feature\Products;

use App\Exports\ProductsExport;
use App\Imports\ProductsImport;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class ProductSupplierTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->first();
        $admin->markEmailAsVerified();
        $this->actingAs($admin);
        $this->category = Category::create(['name' => 'Cat', 'description' => 'x']);
        Warehouse::create(['code' => 'PRINCIPAL', 'name' => 'Principal', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'barcode' => 'BRCD-'.Str::upper(Str::random(8)),
            'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'title' => 'Producto proveedor',
            'category_id' => $this->category->id,
            'buy_price' => 100, 'sell_price' => 250, 'stock' => 5, 'tax_rate' => 0,
        ], $overrides);
    }

    public function test_product_with_existing_and_quick_created_supplier(): void
    {
        $supplier = Supplier::create(['name' => 'Megalabs']);
        $this->post(route('products.store'), $this->payload(['supplier_id' => $supplier->id]))
            ->assertRedirect(route('products.index'));
        $this->assertSame($supplier->id, Product::latest('id')->first()->supplier_id);

        $this->post(route('products.store'), $this->payload(['supplier_name' => 'Carre']))
            ->assertRedirect(route('products.index'));
        $product = Product::latest('id')->first();
        $this->assertSame('Carre', $product->supplier->name);

        // API expone proveedor y filtra por él.
        Sanctum::actingAs(User::where('email', 'arya@gmail.com')->first(), ['*']);
        $this->getJson('/api/v1/products?supplier_id='.$product->supplier_id)
            ->assertOk()->assertJsonPath('data.0.supplier.name', 'Carre');
    }

    public function test_import_and_export_include_supplier(): void
    {
        $csv = "codigo_barras,sku,nombre,categoria,proveedor,precio_compra,precio_venta,existencia\n"
            ."7500000000001,SKU-IMP,Importado,Cat,Benesta,10,20,3\n";
        $path = tempnam(sys_get_temp_dir(), 'prod').'.csv';
        file_put_contents($path, $csv);
        Excel::import(new ProductsImport, $path);
        @unlink($path);

        $product = Product::where('barcode', '7500000000001')->first();
        $this->assertSame('Benesta', $product->supplier->name);

        $export = new ProductsExport;
        $this->assertContains('Proveedor', $export->headings());
        $this->assertContains('Benesta', $export->map($product->load(['category', 'supplier'])));
    }
}
