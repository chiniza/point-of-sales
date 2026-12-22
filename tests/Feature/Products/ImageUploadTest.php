<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ImageUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->first();
        $admin->markEmailAsVerified();
        $this->actingAs($admin);
        Storage::fake('public');
    }

    public function test_product_photo_over_2mb_is_stored_as_webp(): void
    {
        $category = Category::create(['name' => 'Cat', 'description' => 'x']);
        Warehouse::create(['code' => 'PRINCIPAL', 'name' => 'Principal', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);

        // Foto de celular: grande en pixeles y >2 MB de peso reportado.
        $photo = UploadedFile::fake()->image('foto.jpg', 3000, 2000)->size(4096);

        $this->post(route('products.store'), [
            'image' => $photo,
            'barcode' => 'BRCD-'.Str::upper(Str::random(8)),
            'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'title' => 'Producto con foto',
            'category_id' => $category->id,
            'buy_price' => 100,
            'sell_price' => 250,
            'stock' => 5,
            'tax_rate' => 0,
        ])->assertRedirect(route('products.index'));

        $product = Product::latest('id')->first();
        $this->assertStringEndsWith('.webp', basename((string) $product->image));
        Storage::disk('public')->assertExists('products/'.basename((string) $product->image));
    }

    public function test_store_logo_is_stored_as_webp(): void
    {
        $this->post(route('settings.store.update'), [
            'store_name' => 'Tienda Médica Health Care',
            'store_address' => 'Canadá 206',
            'store_logo' => UploadedFile::fake()->image('logo.png', 1200, 1200)->size(3072),
        ])->assertSessionHasNoErrors();

        $logo = Setting::get('store_logo');
        $this->assertNotEmpty($logo);
        $this->assertStringEndsWith('.webp', $logo);
        Storage::disk('public')->assertExists($logo);
    }

    public function test_full_logo_and_icon_are_separate_webp_preserving_proportions(): void
    {
        $this->post(route('settings.store.update'), [
            'store_name' => 'Tienda Médica Health Care',
            'store_address' => 'Canadá 206',
            'store_logo' => UploadedFile::fake()->image('logo-completo.png', 1200, 300),
            'brand_icon' => UploadedFile::fake()->image('icono.png', 300, 600),
        ])->assertSessionHasNoErrors();

        $logo = Setting::get('store_logo');
        $icon = Setting::get('brand_icon');
        $this->assertNotSame($logo, $icon);
        $this->assertSame($icon, Setting::get('brand_favicon'));
        foreach ([[$logo, 1200, 300], [$icon, 300, 600]] as [$path, $width, $height]) {
            $this->assertStringEndsWith('.webp', $path);
            Storage::disk('public')->assertExists($path);
            $size = getimagesizefromstring(Storage::disk('public')->get($path));
            $this->assertSame([$width, $height], [$size[0], $size[1]]);
        }
    }
}
