<?php

namespace Tests\Feature\Products;

use App\Imports\ProductsImport;
use App\Models\Brand;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class ProductBrandImportImageTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_creates_brand_and_downloads_image_as_webp(): void
    {
        Storage::fake('public');
        $img = imagecreatetruecolor(10, 10);
        ob_start(); imagepng($img); $png = ob_get_clean(); imagedestroy($img);
        Http::fake(['cdn.example.com/*' => Http::response($png, 200, ['Content-Type' => 'image/png'])]);

        $csv = "codigo_barras,sku,nombre,categoria,precio_venta,existencia,marca,imagen\n"
            ."7500000000001,SKU-1,Producto Uno,General,100,5,Carre,https://cdn.example.com/foto.png\n";
        $path = tempnam(sys_get_temp_dir(), 'imp').'.csv';
        file_put_contents($path, $csv);

        $import = new ProductsImport;
        Excel::import($import, $path);

        $product = Product::where('barcode', '7500000000001')->firstOrFail();
        $this->assertSame('Carre', $product->brand?->name);
        $rawImage = $product->getRawOriginal('image');
        $this->assertStringEndsWith('.webp', $rawImage);
        Storage::disk('public')->assertExists('products/'.$rawImage);
        $this->assertSame([], $import->getErrors());
    }

    public function test_api_brand_crud_and_product_brand_name(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $admin->markEmailAsVerified();
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/v1/brands', ['name' => 'Megalabs'])->assertCreated();
        $brand = Brand::where('name', 'Megalabs')->firstOrFail();

        $category = \App\Models\Category::create(['name' => 'General', 'description' => '', 'image' => 'default.png']);
        $this->postJson('/api/v1/products', [
            'barcode' => '7500000000002', 'sku' => 'SKU-2', 'title' => 'Producto Dos',
            'category_id' => $category->id, 'sell_price' => 100, 'buy_price' => 50,
            'brand_name' => 'Nueva Marca', 'tax_rate' => 0,
        ])->assertCreated()->assertJsonPath('data.brand.name', 'Nueva Marca');

        $this->getJson('/api/v1/products?brand_id='.$brand->id)->assertOk();
        $this->getJson('/api/v1/brands')->assertOk()->assertJsonPath('data.0.name', 'Megalabs');
    }
}
