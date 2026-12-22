<?php

namespace Tests\Feature\Transactions;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Queries\Transactions\TransactionIndexQuery;
use App\Services\CashierShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Búsqueda POS web: el catálogo debe traer SKU (antes solo barcode, así que
 * buscar por SKU no encontraba nada) y el código exacto del escáner/Enter
 * debe resolver EAN o SKU.
 */
class PosProductSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Warehouse $warehouse;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::firstOrCreate(['name' => 'transactions-access', 'guard_name' => 'web']);

        $this->cashier = User::factory()->create();
        $this->cashier->markEmailAsVerified();
        $this->cashier->givePermissionTo('transactions-access');

        $this->warehouse = Warehouse::create([
            'code' => 'WH-1',
            'name' => 'Vista Hermosa',
            'status' => 'active',
        ]);
        $category = Category::create([
            'name' => 'Movilidad',
            'image' => '',
            'description' => '',
        ]);
        $this->product = Product::create([
            'title' => 'Silla de Ruedas Económica',
            'barcode' => '7501234567890',
            'sku' => 'TMHC-SIL-001',
            'image' => '',
            'description' => '',
            'buy_price' => 1000,
            'sell_price' => 1849,
            'stock' => 10,
            'category_id' => $category->id,
            'tax_type' => 'inclusive',
            'tax_rate' => 0,
            'min_stock' => 0,
            'max_stock' => 100,
            'is_composite' => false,
        ]);
        $this->product->warehouses()->attach($this->warehouse->id, ['stock' => 10]);

        app(CashierShiftService::class)->openShift(
            cashier: $this->cashier,
            actor: $this->cashier,
            openingCash: 0,
            notes: null,
            warehouseId: $this->warehouse->id
        );
    }

    public function test_pos_screen_data_includes_sku_and_barcode(): void
    {
        $data = app(TransactionIndexQuery::class)->posScreenData($this->cashier);

        $product = collect($data['products'])->firstWhere('id', $this->product->id);

        $this->assertNotNull($product);
        $this->assertSame('7501234567890', $product['barcode']);
        $this->assertSame('TMHC-SIL-001', $product['sku']);
    }

    public function test_search_product_resolves_exact_ean(): void
    {
        $this->actingAs($this->cashier)
            ->postJson(route('transactions.searchProduct'), ['barcode' => '7501234567890'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $this->product->id);
    }

    public function test_search_product_resolves_exact_sku_case_insensitively(): void
    {
        $this->actingAs($this->cashier)
            ->postJson(route('transactions.searchProduct'), ['barcode' => ' tmhc-sil-001 '])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $this->product->id);
    }

    public function test_search_product_does_not_resolve_partial_code(): void
    {
        $this->actingAs($this->cashier)
            ->postJson(route('transactions.searchProduct'), ['barcode' => 'TMHC-SIL'])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('data', null);
    }
}
