<?php

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackfillProductWarehousePivotsTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = Category::create(['name' => 'Equipo', 'description' => 'x', 'image' => 'c.png']);
    }

    private function warehouse(string $code, bool $active = true): Warehouse
    {
        return Warehouse::create([
            'code' => $code, 'name' => $code, 'type' => 'branch',
            'is_active' => $active, 'sort_order' => 0,
        ]);
    }

    private function product(int $stock): Product
    {
        self::$seq++;

        return Product::create([
            'category_id' => $this->category->id, 'image' => 'p.png',
            'barcode' => 'BF-'.self::$seq, 'sku' => 'BF-'.self::$seq,
            'title' => 'Producto BF '.self::$seq, 'description' => 'x',
            'buy_price' => 100, 'sell_price' => 200, 'stock' => $stock,
            'tax_rate' => 0, 'is_active' => true,
        ]);
    }

    private function runBackfill(): void
    {
        $migration = require database_path('migrations/2026_12_22_001200_backfill_product_warehouse_pivots.php');
        $migration->up();
    }

    private function pivotStock(Product $product, Warehouse $warehouse): ?int
    {
        $row = ProductWarehouse::where('product_id', $product->id)
            ->where('warehouse_id', $warehouse->id)
            ->first();

        return $row === null ? null : (int) $row->stock;
    }

    public function test_missing_active_branch_pivots_are_created_at_zero_without_inventing_stock(): void
    {
        $vh = $this->warehouse('VH');
        $contry = $this->warehouse('CT');
        $inactive = $this->warehouse('OLD', active: false);

        // Pivot solo en Vista Hermosa: Contry nace en 0, inactiva no nace.
        $withPivot = $this->product(50);
        $vh->products()->attach($withPivot->id, ['stock' => 50]);

        // Sin ningún pivot y 2 sucursales activas: 0 en ambas, el
        // agregado no se asigna a ninguna (no inventar ubicación).
        $orphan = $this->product(30);

        $this->runBackfill();

        $this->assertSame(50, $this->pivotStock($withPivot, $vh));
        $this->assertSame(0, $this->pivotStock($withPivot, $contry));
        $this->assertNull($this->pivotStock($withPivot, $inactive));
        $this->assertSame(0, $this->pivotStock($orphan, $vh));
        $this->assertSame(0, $this->pivotStock($orphan, $contry));
        // Agregados intactos: el descuadre del huérfano queda visible
        // para inventory:reconcile, no se maquilla.
        $this->assertSame(50, (int) $withPivot->fresh()->stock);
        $this->assertSame(30, (int) $orphan->fresh()->stock);
    }

    public function test_single_active_warehouse_inherits_aggregate_only_when_product_has_no_pivot_anywhere(): void
    {
        $main = $this->warehouse('PRINCIPAL');
        $inactive = $this->warehouse('OLD', active: false);

        $orphan = $this->product(12);
        $inInactive = $this->product(7);
        $inactive->products()->attach($inInactive->id, ['stock' => 7]);

        $this->runBackfill();

        // Único almacén activo + sin pivot: el agregado es suyo.
        $this->assertSame(12, $this->pivotStock($orphan, $main));
        // Con pivot en almacén inactivo no se mueve stock: activa en 0.
        $this->assertSame(0, $this->pivotStock($inInactive, $main));
        $this->assertSame(7, $this->pivotStock($inInactive, $inactive));
    }

    public function test_backfill_is_idempotent_and_never_overwrites_existing_stock(): void
    {
        $vh = $this->warehouse('VH');
        $contry = $this->warehouse('CT');
        $product = $this->product(50);
        $vh->products()->attach($product->id, ['stock' => 50]);

        $this->runBackfill();
        // Stock capturado después en la sucursal nueva.
        ProductWarehouse::where('product_id', $product->id)
            ->where('warehouse_id', $contry->id)
            ->update(['stock' => 5]);

        $this->runBackfill();
        $this->runBackfill();

        $this->assertSame(2, ProductWarehouse::where('product_id', $product->id)->count());
        $this->assertSame(50, $this->pivotStock($product, $vh));
        $this->assertSame(5, $this->pivotStock($product, $contry));
    }
}
