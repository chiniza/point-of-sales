<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Con listas activas no hay precio base en el formulario: el precio
 * Menudeo es el precio de venta y products.sell_price se sincroniza.
 */
class ProductPrimaryPriceListTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private PriceList $menudeo;

    private PriceList $mayoreo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $admin->markEmailAsVerified();
        $this->actingAs($admin);
        $this->admin = $admin;

        $this->category = Category::create(['name' => 'Equipo', 'image' => '', 'description' => '']);
        Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
        $this->menudeo = PriceList::firstOrCreate(['slug' => 'menudeo'], ['name' => 'Menudeo', 'customer_scope' => 'all', 'is_active' => true, 'priority' => -100]);
        $this->mayoreo = PriceList::firstOrCreate(['slug' => 'mayoreo'], ['name' => 'Mayoreo', 'customer_scope' => 'segment', 'is_active' => true, 'priority' => 100]);
    }

    private User $admin;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'barcode' => 'BRCD-'.Str::upper(Str::random(10)),
            'sku' => 'SKU-'.Str::upper(Str::random(10)),
            'title' => 'Andadera',
            'description' => '',
            'category_id' => $this->category->id,
            'buy_price' => 100,
            'stock' => 5,
            'tax_rate' => 0,
        ], $overrides);
    }

    public function test_store_without_base_price_uses_menudeo_as_sell_price(): void
    {
        $this->post(route('products.store'), $this->payload([
            'price_list_prices' => [$this->menudeo->id => 250, $this->mayoreo->id => 200],
        ]))->assertRedirect(route('products.index'));

        $product = Product::latest('id')->firstOrFail();
        $this->assertSame(250, (int) $product->sell_price);
        $this->assertDatabaseHas('price_list_items', ['product_id' => $product->id, 'price_list_id' => $this->menudeo->id, 'price' => 250]);
        $this->assertDatabaseHas('price_list_items', ['product_id' => $product->id, 'price_list_id' => $this->mayoreo->id, 'price' => 200]);
    }

    public function test_update_menudeo_wins_over_stale_base_price(): void
    {
        $product = Product::create([
            'title' => 'Silla', 'barcode' => 'P-1', 'sku' => 'P-1', 'image' => '', 'description' => '',
            'category_id' => $this->category->id, 'buy_price' => 100, 'sell_price' => 999, 'stock' => 5, 'tax_rate' => 0,
        ]);

        $this->put(route('products.update', $product), $this->payload([
            'barcode' => 'P-1', 'sku' => 'P-1', 'sell_price' => 999,
            'price_list_prices' => [$this->menudeo->id => 300, $this->mayoreo->id => ''],
        ]))->assertRedirect(route('products.index'));

        $this->assertSame(300, (int) $product->fresh()->sell_price);
        $this->assertDatabaseHas('price_list_items', ['product_id' => $product->id, 'price_list_id' => $this->menudeo->id, 'price' => 300]);
    }

    public function test_api_store_without_sell_price_and_update_menudeo_only(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $response = $this->postJson('/api/v1/products', [
            'title' => 'Muletas', 'barcode' => 'API-1', 'category_id' => $this->category->id,
            'buy_price' => 100, 'price_list_prices' => [(string) $this->menudeo->id => 450],
        ])->assertCreated()->assertJsonPath('data.sell_price', 450);

        $id = $response->json('data.id');
        $this->putJson("/api/v1/products/{$id}", [
            'price_list_prices' => [(string) $this->menudeo->id => 475],
        ])->assertOk()->assertJsonPath('data.sell_price', 475);
        $this->assertSame(475, (int) Product::findOrFail($id)->sell_price);
    }

    public function test_without_active_lists_base_price_is_still_required(): void
    {
        PriceList::query()->update(['is_active' => false]);

        $this->post(route('products.store'), $this->payload())
            ->assertSessionHasErrors('sell_price');

        $this->post(route('products.store'), $this->payload(['sell_price' => 250]))
            ->assertRedirect(route('products.index'));
        $this->assertSame(250, (int) Product::latest('id')->firstOrFail()->sell_price);
    }
}
