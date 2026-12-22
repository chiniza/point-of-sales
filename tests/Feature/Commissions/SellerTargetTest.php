<?php

namespace Tests\Feature\Commissions;

use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\SellerTargetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SellerTargetTest extends TestCase
{
    use RefreshDatabase;

    public function test_progress_includes_tax_excludes_shipping_and_deducts_returns_with_tax(): void
    {
        $seller = User::create(['name' => 'Vendedora', 'email' => 'meta@tmhc.mx', 'password' => 'secret123', 'monthly_sales_target' => 10000]);
        $noTarget = User::create(['name' => 'Sin Meta', 'email' => 'sinmeta@tmhc.mx', 'password' => 'secret123']);
        $warehouse = Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);

        // Venta paquetería: producto 1,160 con IVA (1,000 + 160) + envío 100 sumado.
        $sale = Transaction::create([
            'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-META-1',
            'cash' => 1260, 'change' => 0, 'discount' => 0, 'grand_total' => 1260, 'tax_total' => 160,
            'shipping_cost' => 100, 'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        // Devolución completada de 126: proporción con IVA y sin envío = 116.
        SalesReturn::create([
            'transaction_id' => $sale->id, 'warehouse_id' => $warehouse->id, 'status' => 'completed',
            'total_return_amount' => 126, 'notes' => 'prueba', 'code' => 'RET-META-1',
        ]);
        // Venta del vendedor sin meta, 0% IVA: cuenta completa.
        Transaction::create([
            'cashier_id' => $noTarget->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-META-2',
            'cash' => 500, 'change' => 0, 'discount' => 0, 'grand_total' => 500, 'tax_total' => 0,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);

        $rows = collect(app(SellerTargetService::class)->progress())->keyBy('id');

        // Meta con IVA: 1,260 - 100 envío - 116 devolución con IVA/sin envío = 1,044.
        // La meta configurada se compara tal cual: 1,044 / 10,000 = 10.4%.
        $this->assertSame(1044.0, $rows[$seller->id]['sold']);
        $this->assertSame(10000.0, $rows[$seller->id]['target']);
        $this->assertTrue($rows[$seller->id]['has_target']);
        $this->assertSame(10.4, $rows[$seller->id]['percent']);
        $this->assertSame(500.0, $rows[$noTarget->id]['sold']);
        $this->assertFalse($rows[$noTarget->id]['has_target']);
        $this->assertSame(0.0, $rows[$noTarget->id]['target']);
    }
    public function test_progress_uses_payment_month_not_creation_month(): void
    {
        $seller = User::create(['name' => 'Vendedora', 'email' => 'meta2@tmhc.mx', 'password' => 'secret123', 'monthly_sales_target' => 10000]);
        $warehouse = Warehouse::create(['code' => 'CO', 'name' => 'Contry', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);

        // Crédito vendido el mes pasado y cobrado este mes: cuenta este mes.
        $sale = Transaction::create([
            'cashier_id' => $seller->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'INV-META-3',
            'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => 1160, 'tax_total' => 160,
            'payment_method' => 'pay_later', 'payment_status' => 'unpaid',
        ]);
        DB::table('transactions')->where('id', $sale->id)
            ->update(['created_at' => now()->subMonthNoOverflow(), 'updated_at' => now()->subMonthNoOverflow()]);
        $sale->update(['payment_status' => 'paid']);
        $this->assertNotNull($sale->fresh()->paid_at);

        $thisMonth = collect(app(SellerTargetService::class)->progress())->keyBy('id');
        $lastMonth = collect(app(SellerTargetService::class)->progress(now()->subMonthNoOverflow()))->keyBy('id');
        $this->assertSame(1160.0, $thisMonth[$seller->id]['sold']);
        $this->assertSame(0.0, $lastMonth[$seller->id]['sold']);
    }

}
