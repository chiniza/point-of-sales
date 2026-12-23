<?php

namespace Tests\Feature\SalesReturn;

use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * P0-1 auditoría 2026-12-22: devoluciones reembolsaban de más.
 * detail.price es el total de línea; los montos son enteros.
 */
class SalesReturnP0FixesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Warehouse $warehouse;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['transactions-access', 'sales-returns-access', 'sales-returns-create', 'sales-returns-complete'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $this->user = User::factory()->create();
        $this->user->givePermissionTo(['transactions-access', 'sales-returns-access', 'sales-returns-create', 'sales-returns-complete']);
        CashierShift::create([
            'user_id' => $this->user->id,
            'opened_by' => $this->user->id,
            'opened_at' => now(),
            'opening_cash' => 0,
            'expected_cash' => 0,
            'status' => 'open',
        ]);

        $this->warehouse = Warehouse::create([
            'code' => 'VH-'.Str::upper(Str::random(4)),
            'name' => 'Vista Hermosa',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
        ]);
        $this->category = Category::create([
            'name' => 'Cat '.Str::upper(Str::random(5)),
            'description' => 'x',
            'image' => 'c.png',
        ]);
    }

    public function test_return_all_qty_refunds_line_total_minus_prorated_discount_not_qty_times_total(): void
    {
        $product = $this->product(sellPrice: 100, stock: 0);
        // 3 x $100, descuento manual $30: pagó $270.
        [$transaction, $detail] = $this->sale([[$product, 3, 300]], discount: 30);

        $this->storeReturn($transaction, [[
            'transaction_detail_id' => $detail->id,
            'qty_return' => 3,
            'return_reason' => 'x',
            'restock_to_inventory' => true,
        ]])->assertSessionDoesntHaveErrors();

        $salesReturn = SalesReturn::first();
        $this->assertSame(270, $salesReturn->total_return_amount);
        $this->assertSame(270, $salesReturn->refund_amount);
        $this->assertSame(270, $salesReturn->items()->first()->subtotal);
        $this->assertSame(90, $salesReturn->items()->first()->unit_price);
    }

    public function test_order_discount_is_allocated_across_lines_by_weight(): void
    {
        $a = $this->product(sellPrice: 100, stock: 0);
        $b = $this->product(sellPrice: 100, stock: 0);
        // Líneas 300 + 100, descuento 40 => netos 270 y 90.
        [$transaction, $detailA, $detailB] = $this->sale([[$a, 3, 300], [$b, 1, 100]], discount: 40);

        $this->storeReturn($transaction, [
            ['transaction_detail_id' => $detailA->id, 'qty_return' => 1, 'return_reason' => 'x', 'restock_to_inventory' => true],
            ['transaction_detail_id' => $detailB->id, 'qty_return' => 1, 'return_reason' => 'x', 'restock_to_inventory' => true],
        ])->assertSessionDoesntHaveErrors();

        // 90 (1 de 3 del neto 270) + 90 = 180.
        $this->assertSame(180, SalesReturn::first()->total_return_amount);
    }

    public function test_partial_returns_sum_exactly_to_line_net_with_cumulative_rounding(): void
    {
        $product = $this->product(sellPrice: 34, stock: 0);
        [$transaction, $detail] = $this->sale([[$product, 3, 100]]);

        $this->storeReturn($transaction, [[
            'transaction_detail_id' => $detail->id, 'qty_return' => 1, 'return_reason' => 'x', 'restock_to_inventory' => true,
        ]]);
        $first = SalesReturn::first();
        $this->assertSame(33, $first->total_return_amount);
        $this->complete($first)->assertSessionDoesntHaveErrors();

        $this->storeReturn($transaction, [[
            'transaction_detail_id' => $detail->id, 'qty_return' => 2, 'return_reason' => 'x', 'restock_to_inventory' => true,
        ]]);
        $second = SalesReturn::latest('id')->first();
        $this->assertSame(67, $second->total_return_amount);
    }

    public function test_duplicate_rows_accumulate_against_sold_minus_returned_cap(): void
    {
        $product = $this->product(sellPrice: 100, stock: 0);
        [$transaction, $detail] = $this->sale([[$product, 3, 300]]);

        $this->storeReturn($transaction, [
            ['transaction_detail_id' => $detail->id, 'qty_return' => 2, 'return_reason' => 'x', 'restock_to_inventory' => true],
            ['transaction_detail_id' => $detail->id, 'qty_return' => 2, 'return_reason' => 'x', 'restock_to_inventory' => true],
        ])->assertInvalid(['items']);
        $this->assertDatabaseCount('sales_returns', 0);

        $this->storeReturn($transaction, [
            ['transaction_detail_id' => $detail->id, 'qty_return' => 1, 'return_reason' => 'x', 'restock_to_inventory' => true],
            ['transaction_detail_id' => $detail->id, 'qty_return' => 1, 'return_reason' => 'x', 'restock_to_inventory' => true],
        ])->assertSessionDoesntHaveErrors();

        $salesReturn = SalesReturn::first();
        $this->assertSame(1, $salesReturn->items()->count());
        $this->assertSame(2, $salesReturn->items()->first()->qty_return);
        $this->assertSame(200, $salesReturn->total_return_amount);
    }

    public function test_exchange_unit_price_is_capped_by_server_sell_price_and_netted(): void
    {
        $product = $this->product(sellPrice: 100, stock: 0);
        $replacement = $this->product(sellPrice: 70, stock: 5);
        [$transaction, $detail] = $this->sale([[$product, 1, 100]]);

        $this->storeReturn($transaction, [[
            'transaction_detail_id' => $detail->id,
            'qty_return' => 1,
            'return_reason' => 'x',
            'restock_to_inventory' => true,
            'exchange_product_id' => $replacement->id,
            'exchange_qty' => 1,
            'exchange_unit_price' => 999999,
        ]])->assertSessionDoesntHaveErrors();

        $salesReturn = SalesReturn::first();
        $this->assertSame(70, $salesReturn->items()->first()->exchange_unit_price);
        // Neto: 100 devuelto - 70 reemplazo.
        $this->assertSame(30, $salesReturn->total_return_amount);
        $this->assertSame(30, $salesReturn->refund_amount);
    }

    public function test_exchange_without_branch_pivot_stock_is_blocked_and_never_negative(): void
    {
        $product = $this->product(sellPrice: 100, stock: 0);
        // Agregado global sobra, pero en la sucursal de la venta hay 1.
        $replacement = $this->product(sellPrice: 100, stock: 10);
        $this->warehouse->products()->attach($replacement->id, ['stock' => 1]);
        [$transaction, $detail] = $this->sale([[$product, 2, 200]]);

        $this->storeReturn($transaction, [[
            'transaction_detail_id' => $detail->id,
            'qty_return' => 2,
            'return_reason' => 'x',
            'restock_to_inventory' => true,
            'exchange_product_id' => $replacement->id,
            'exchange_qty' => 2,
        ]])->assertSessionDoesntHaveErrors();

        $salesReturn = SalesReturn::first();
        $this->complete($salesReturn)->assertSessionHasErrors('sales_return');

        $this->assertSame('draft', $salesReturn->fresh()->status->value);
        $this->assertSame(0, $product->fresh()->stock);
        $this->assertSame(10, $replacement->fresh()->stock);
        $this->assertDatabaseHas('product_warehouse', [
            'product_id' => $replacement->id,
            'warehouse_id' => $this->warehouse->id,
            'stock' => 1,
        ]);
    }

    public function test_restock_creates_missing_pivot_in_sale_branch(): void
    {
        $product = $this->product(sellPrice: 100, stock: 4);
        [$transaction, $detail] = $this->sale([[$product, 1, 100]]);

        $this->storeReturn($transaction, [[
            'transaction_detail_id' => $detail->id, 'qty_return' => 1, 'return_reason' => 'x', 'restock_to_inventory' => true,
        ]]);
        $this->complete(SalesReturn::first())->assertSessionDoesntHaveErrors();

        $this->assertSame(5, $product->fresh()->stock);
        $this->assertDatabaseHas('product_warehouse', [
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouse->id,
            'stock' => 1,
        ]);
    }

    public function test_completing_legacy_inflated_draft_recalculates_server_side(): void
    {
        $product = $this->product(sellPrice: 100, stock: 0);
        [$transaction, $detail] = $this->sale([[$product, 3, 300]]);

        $salesReturn = SalesReturn::create([
            'code' => 'SR-LEGACY',
            'transaction_id' => $transaction->id,
            'customer_id' => $transaction->customer_id,
            'cashier_id' => $this->user->id,
            'status' => 'draft',
            'return_type' => 'refund_cash',
            'refund_amount' => 900,
            'credited_amount' => 0,
            'total_return_amount' => 900,
        ]);
        $salesReturn->items()->create([
            'transaction_detail_id' => $detail->id,
            'product_id' => $product->id,
            'qty_sold' => 3,
            'qty_returned_before' => 0,
            'qty_return' => 3,
            'unit_price' => 300,
            'subtotal' => 900,
            'return_reason' => 'x',
            'restock_to_inventory' => true,
        ]);

        $this->complete($salesReturn)->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('sales_returns', [
            'id' => $salesReturn->id,
            'status' => 'completed',
            'total_return_amount' => 300,
            'refund_amount' => 300,
        ]);
        $this->assertSame(3, $product->fresh()->stock);
    }

    public function test_second_draft_cannot_complete_beyond_returnable_qty(): void
    {
        $product = $this->product(sellPrice: 100, stock: 0);
        [$transaction, $detail] = $this->sale([[$product, 1, 100]]);

        $item = [[
            'transaction_detail_id' => $detail->id, 'qty_return' => 1, 'return_reason' => 'x', 'restock_to_inventory' => true,
        ]];
        $this->storeReturn($transaction, $item);
        $this->storeReturn($transaction, $item);
        [$first, $second] = SalesReturn::orderBy('id')->get();

        $this->complete($first)->assertSessionDoesntHaveErrors();
        $this->complete($second)->assertSessionHasErrors('items');

        $this->assertSame(1, $product->fresh()->stock);
        $this->assertSame('draft', $second->fresh()->status->value);
    }

    public function test_composite_return_restocks_components_not_the_composite(): void
    {
        $componentA = $this->product(sellPrice: 10, stock: 5);
        $componentB = $this->product(sellPrice: 10, stock: 7);
        $this->warehouse->products()->attach($componentA->id, ['stock' => 5]);
        $this->warehouse->products()->attach($componentB->id, ['stock' => 7]);

        $composite = $this->product(sellPrice: 100, stock: 0, composite: true);
        $composite->components()->attach($componentA->id, ['qty' => 2]);
        $composite->components()->attach($componentB->id, ['qty' => 3]);

        [$transaction, $detail] = $this->sale([[$composite, 2, 200]]);

        $this->storeReturn($transaction, [[
            'transaction_detail_id' => $detail->id, 'qty_return' => 1, 'return_reason' => 'x', 'restock_to_inventory' => true,
        ]]);
        $this->complete(SalesReturn::first())->assertSessionDoesntHaveErrors();

        $this->assertSame(0, $composite->fresh()->stock);
        $this->assertSame(7, $componentA->fresh()->stock);
        $this->assertSame(10, $componentB->fresh()->stock);
        $this->assertDatabaseHas('product_warehouse', ['product_id' => $componentA->id, 'warehouse_id' => $this->warehouse->id, 'stock' => 7]);
        $this->assertDatabaseHas('product_warehouse', ['product_id' => $componentB->id, 'warehouse_id' => $this->warehouse->id, 'stock' => 10]);
    }

    public function test_batch_return_restocks_allocations_in_order_to_quarantine(): void
    {
        $product = $this->product(sellPrice: 100, stock: 0);
        [$transaction, $detail] = $this->sale([[$product, 3, 300]]);

        $batch1 = ProductBatch::create([
            'product_id' => $product->id, 'warehouse_id' => $this->warehouse->id,
            'batch_number' => 'L1', 'received_at' => now()->subDays(2), 'stock' => 0,
        ]);
        $batch2 = ProductBatch::create([
            'product_id' => $product->id, 'warehouse_id' => $this->warehouse->id,
            'batch_number' => 'L2', 'received_at' => now()->subDay(), 'stock' => 0,
        ]);
        $detail->batchAllocations()->create(['product_batch_id' => $batch1->id, 'qty' => 2]);
        $detail->batchAllocations()->create(['product_batch_id' => $batch2->id, 'qty' => 1]);

        $this->storeReturn($transaction, [[
            'transaction_detail_id' => $detail->id, 'qty_return' => 2, 'return_reason' => 'x', 'restock_to_inventory' => true,
        ]]);
        $this->complete(SalesReturn::first())->assertSessionDoesntHaveErrors();
        // La devolución entra a cuarentena (lote nuevo), no al lote original vendible.
        $this->assertSame(0, $batch1->fresh()->stock);
        $this->assertSame(0, $batch2->fresh()->stock);
        $this->assertSame(2, (int) ProductBatch::where('batch_number', 'like', 'L1-CUARENTENA-%')->where('status', 'quarantine')->sum('stock'));

        $this->storeReturn($transaction, [[
            'transaction_detail_id' => $detail->id, 'qty_return' => 1, 'return_reason' => 'x', 'restock_to_inventory' => true,
        ]]);
        $this->complete(SalesReturn::latest('id')->first())->assertSessionDoesntHaveErrors();
        $this->assertSame(2, (int) ProductBatch::where('batch_number', 'like', 'L1-CUARENTENA-%')->where('status', 'quarantine')->sum('stock'));
        $this->assertSame(1, (int) ProductBatch::where('batch_number', 'like', 'L2-CUARENTENA-%')->where('status', 'quarantine')->sum('stock'));
    }

    private function product(int $sellPrice, int $stock, bool $composite = false): Product
    {
        return Product::create([
            'category_id' => $this->category->id,
            'image' => 'p.png',
            'barcode' => 'BC-'.Str::upper(Str::random(10)),
            'sku' => 'SKU-'.Str::upper(Str::random(10)),
            'title' => 'Prod '.Str::upper(Str::random(4)),
            'description' => 'x',
            'buy_price' => 50,
            'sell_price' => $sellPrice,
            'stock' => $stock,
            'tax_rate' => 0,
            'is_composite' => $composite,
        ]);
    }

    /**
     * @param  array<int, array{0: Product, 1: int, 2: int}>  $lines  [producto, qty, total de línea]
     * @return array<int, mixed> [Transaction, ...detalles]
     */
    private function sale(array $lines, int $discount = 0): array
    {
        $customer = Customer::create(['name' => 'Cliente', 'no_telp' => '81', 'address' => 'x']);
        $linesTotal = collect($lines)->sum(fn ($line) => $line[2]);

        $transaction = Transaction::create([
            'cashier_id' => $this->user->id,
            'warehouse_id' => $this->warehouse->id,
            'customer_id' => $customer->id,
            'invoice' => 'TRX-'.Str::upper(Str::random(8)),
            'cash' => $linesTotal - $discount,
            'change' => 0,
            'discount' => $discount,
            'shipping_cost' => 0,
            'grand_total' => $linesTotal - $discount,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);

        $details = [];
        foreach ($lines as [$product, $qty, $lineTotal]) {
            $details[] = $transaction->details()->create([
                'product_id' => $product->id,
                'qty' => $qty,
                'conversion_factor' => 1,
                'price' => $lineTotal,
            ]);
        }

        return [$transaction->fresh(['details', 'receivable']), ...$details];
    }

    private function storeReturn(Transaction $transaction, array $items)
    {
        return $this->actingAs($this->user)->post(route('sales-returns.store', $transaction), [
            'return_type' => 'refund_cash',
            'items' => $items,
        ]);
    }

    private function complete(SalesReturn $salesReturn)
    {
        return $this->from(route('sales-returns.show', $salesReturn))
            ->actingAs($this->user)
            ->post(route('sales-returns.complete', $salesReturn));
    }
}
