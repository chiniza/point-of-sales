<?php

namespace Tests\Feature\Commissions;

use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\SellerTargetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SellerTargetTest extends TestCase
{
    use RefreshDatabase;

    public function test_progress_is_net_without_tax_or_shipping_and_deducts_returns(): void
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
        // Devolución completada de 126 con IVA/envío proporcional: neto 100.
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

        // 1,260 - 160 IVA - 100 envío - 100 devolución neta = 900.
        $this->assertSame(900.0, $rows[$seller->id]['sold']);
        $this->assertTrue($rows[$seller->id]['has_target']);
        $this->assertSame(9.0, $rows[$seller->id]['percent']);
        $this->assertSame(500.0, $rows[$noTarget->id]['sold']);
        $this->assertFalse($rows[$noTarget->id]['has_target']);
        $this->assertSame(0.0, $rows[$noTarget->id]['target']);
    }
}
