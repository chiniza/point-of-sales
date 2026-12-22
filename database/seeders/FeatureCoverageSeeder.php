<?php

namespace Database\Seeders;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\GoodsReceiving;
use App\Models\GoodsReceivingItem;
use App\Models\Payable;
use App\Models\PayablePayment;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use App\Models\StockMutation;
use App\Models\StockOpname;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use App\Services\GoodsReceivingService;
use App\Services\PurchaseOrderService;
use App\Services\StockMutationService;
use App\Services\SupplierReturnService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DORMIDO (TMHC/MX): datos de demostración del restaurante indonesio
 * original (Cafeatrya). No forma parte de DatabaseSeeder y NO debe
 * correrse en producción ni en la tienda real; solo lo invoca
 * DemoSeeder de forma explícita y optativa. Los textos de ejemplo
 * que queden en indonesio/inglés son datos demo dormidos, no textos
 * de la interfaz.
 */
class FeatureCoverageSeeder extends Seeder
{
    public function run(): void
    {
        if (! $this->requiredTablesExist()) {
            $this->command?->warn('Se omite FeatureCoverageSeeder porque no existen las tablas requeridas.');

            return;
        }

        $admin = User::where('email', 'arya@gmail.com')->first() ?? User::first();
        $cashier = User::where('email', 'cashier@gmail.com')->first() ?? $admin;

        if (! $admin || ! $cashier) {
            $this->command?->warn('Se omite FeatureCoverageSeeder porque faltan los usuarios de ejemplo.');

            return;
        }

        $suppliers = Supplier::orderBy('name')->get()->keyBy('name');
        $products = Product::orderBy('id')->get()->keyBy('barcode');

        if ($suppliers->isEmpty() || $products->isEmpty()) {
            $this->command?->warn('Se omite FeatureCoverageSeeder porque faltan proveedores o productos.');

            return;
        }

        $this->command?->info('Sembrando datos de cobertura de funciones...');

        $this->resetFeatureData();
        $this->seedStoreSettings();
        $bankAccounts = $this->seedBankAccounts();
        $this->configurePaymentSettings();
        $this->assignBankTransferTransaction($bankAccounts, $cashier);

        Auth::setUser($admin);

        try {
            $this->seedPurchaseFlow($admin, $cashier, $suppliers, $products);
            $this->seedStockOpnames($admin, $products);
            $this->seedSupplementaryAuditLogs($admin, $cashier, $bankAccounts);
        } finally {
            Auth::logout();
        }
    }

    private function requiredTablesExist(): bool
    {
        return collect([
            'bank_accounts',
            'settings',
            'purchase_orders',
            'purchase_order_items',
            'goods_receivings',
            'goods_receiving_items',
            'supplier_returns',
            'supplier_return_items',
            'stock_opnames',
            'stock_opname_items',
            'stock_mutations',
            'audit_logs',
            'payables',
            'payable_payments',
        ])->every(fn (string $table) => Schema::hasTable($table));
    }

    private function resetFeatureData(): void
    {
        $purchasePayableIds = Payable::query()
            ->whereNotNull('purchase_order_id')
            ->pluck('id');

        if ($purchasePayableIds->isNotEmpty()) {
            PayablePayment::query()->whereIn('payable_id', $purchasePayableIds)->delete();
        }

        AuditLog::query()
            ->whereIn('module', ['purchase', 'bank_accounts', 'store_settings', 'payment_settings', 'cashier_shifts'])
            ->delete();

        AuditLog::query()
            ->where('module', 'payable')
            ->where('description', 'like', 'Hutang otomatis dari penerimaan PO %')
            ->delete();

        AuditLog::query()
            ->where('module', 'stock')
            ->where(function ($query) {
                $query
                    ->where('description', 'like', 'Stok masuk dari penerimaan barang %')
                    ->orWhere('description', 'like', 'Stok keluar dari retur supplier %')
                    ->orWhere('description', 'Stock opname difinalisasi.%')
                    ->orWhere('description', 'like', 'Stok produk disesuaikan melalui stock opname.%');
            })
            ->delete();

        StockMutation::query()
            ->whereIn('reference_type', ['goods_receiving', 'supplier_return', 'stock_opname'])
            ->delete();

        Schema::disableForeignKeyConstraints();

        try {
            SupplierReturnItem::truncate();
            SupplierReturn::truncate();
            GoodsReceivingItem::truncate();
            GoodsReceiving::truncate();
            Payable::query()->whereNotNull('purchase_order_id')->delete();
            PurchaseOrderItem::truncate();
            PurchaseOrder::truncate();

            DB::table('stock_opname_items')->delete();
            StockOpname::truncate();

            BankAccount::truncate();
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function seedStoreSettings(): void
    {
        $settings = [
            'monthly_sales_target' => ['value' => '15000000', 'description' => 'Meta de ventas mensual'],
            'store_name' => ['value' => 'Cafeatrya', 'description' => 'Nombre de la tienda'],
            'store_logo' => ['value' => null, 'description' => 'Logotipo de la tienda'],
            'store_address' => ['value' => 'Jl. Raya Tajurhalang No. 21, Tajurhalang, Kabupaten Bogor', 'description' => 'Dirección completa de la tienda'],
            'store_phone' => ['value' => '0251-8765432', 'description' => 'Teléfono de la tienda'],
            'store_email' => ['value' => 'hello@cafeatrya.id', 'description' => 'Correo de la tienda'],
            'store_website' => ['value' => 'https://cafeatrya.id', 'description' => 'Sitio web o redes sociales'],
            'store_city' => ['value' => 'Kabupaten Bogor', 'description' => 'Ciudad/municipio de la tienda'],
            'store_npwp' => ['value' => '09.345.678.9-404.000', 'description' => 'RFC de la tienda (NPWP en el demo indonesio)'],
            'store_nib' => ['value' => '1234567890123', 'description' => 'NIB de la tienda (registro indonesio, solo demo)'],
            'tax_default_rate' => ['value' => '16.00', 'description' => 'Tasa de IVA por defecto (%)'],
            'printer_auto_print' => ['value' => '1', 'description' => 'Imprime el ticket automáticamente después de la transacción'],
            'printer_paper_size' => ['value' => '80mm', 'description' => 'Tamaño de papel de la impresora (58/80 mm)'],
            'wa_service_url' => ['value' => 'http://localhost:3001', 'description' => 'URL del servicio de WhatsApp'],
            'wa_enabled' => ['value' => '0', 'description' => 'Activa la integración con WhatsApp'],
            'wa_auto_reminder' => ['value' => '1', 'description' => 'Envía recordatorios automáticos por WhatsApp'],
            'wa_auto_invoice' => ['value' => '1', 'description' => 'Envía la factura automáticamente por WhatsApp'],
            'discount_approval_threshold' => ['value' => '50000', 'description' => 'Monto de descuento que requiere aprobación'],
            'discount_approval_percent_threshold' => ['value' => '10', 'description' => 'Porcentaje de descuento que requiere aprobación'],
            'loyalty_enable_earn' => ['value' => '1', 'description' => 'Activa la acumulación de puntos de lealtad'],
            'loyalty_enable_redeem' => ['value' => '1', 'description' => 'Activa el canje de puntos de lealtad'],
            'loyalty_earn_rate_amount' => ['value' => '10000', 'description' => 'Monto de compra para ganar 1 punto'],
            'loyalty_redeem_point_value' => ['value' => '100', 'description' => 'Valor en pesos de 1 punto al canjearlo'],
            'loyalty_tier_regular_threshold' => ['value' => '0', 'description' => 'Umbral de compra total del nivel Regular'],
            'loyalty_tier_silver_threshold' => ['value' => '500000', 'description' => 'Umbral de compra total del nivel Plata'],
            'loyalty_tier_gold_threshold' => ['value' => '1500000', 'description' => 'Umbral de compra total del nivel Oro'],
            'loyalty_tier_platinum_threshold' => ['value' => '3000000', 'description' => 'Umbral de compra total del nivel Platino'],
        ];

        foreach ($settings as $key => $payload) {
            Setting::updateOrCreate(
                ['key' => $key],
                [
                    'value' => $payload['value'],
                    'description' => $payload['description'],
                ]
            );
        }
    }

    private function seedBankAccounts(): Collection
    {
        $rows = collect([
            [
                'bank_name' => 'BBVA',
                'account_number' => '0149988776',
                'account_name' => 'PT Cafeatrya Bogor',
                'is_active' => true,
                'sort_order' => 0,
            ],
            [
                'bank_name' => 'Banorte',
                'account_number' => '1370012345678',
                'account_name' => 'PT Cafeatrya Bogor',
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'bank_name' => 'Santander',
                'account_number' => '002401998877503',
                'account_name' => 'PT Cafeatrya Bogor',
                'is_active' => false,
                'sort_order' => 2,
            ],
        ]);

        return $rows->map(function (array $row) {
            return BankAccount::create($row);
        })->keyBy('bank_name');
    }

    private function configurePaymentSettings(): void
    {
        PaymentSetting::firstOrCreate([], [
            'default_gateway' => 'cash',
            'bank_transfer_enabled' => true,
            'midtrans_enabled' => false,
            'xendit_enabled' => false,
        ]);
    }

    private function assignBankTransferTransaction(Collection $bankAccounts, User $cashier): void
    {
        $bankAccount = $bankAccounts->get('BBVA');
        $transaction = Transaction::query()
            ->whereNull('customer_id')
            ->latest('id')
            ->first();

        if (! $bankAccount || ! $transaction) {
            return;
        }

        $grandTotal = (int) $transaction->grand_total;

        $transaction->update([
            'cashier_id' => $cashier->id,
            'payment_method' => PaymentSetting::GATEWAY_BANK_TRANSFER,
            'payment_status' => 'paid',
            'payment_reference' => 'TRF-'.$transaction->invoice,
            'bank_account_id' => $bankAccount->id,
            'cash' => $grandTotal,
            'change' => 0,
        ]);
    }

    private function seedPurchaseFlow(
        User $admin,
        User $cashier,
        Collection $suppliers,
        Collection $products
    ): void {
        $purchaseOrderService = app(PurchaseOrderService::class);
        $goodsReceivingService = app(GoodsReceivingService::class);
        $supplierReturnService = app(SupplierReturnService::class);
        $warehouseId = Warehouse::where('code', 'WH-TJH')->value('id');

        $draftOrder = $purchaseOrderService->createOrder(
            [
                'supplier_id' => $suppliers->get('PT Kemasan Andalan')?->id,
                'warehouse_id' => $warehouseId,
                'notes' => 'Draft PO kemasan cup dan paper bag untuk minggu depan.',
            ],
            [
                [
                    'product_id' => $products->get('BBK-0010')?->id,
                    'qty_ordered' => 2000,
                    'unit_price' => 550,
                ],
                [
                    'product_id' => $products->get('BBK-0012')?->id,
                    'qty_ordered' => 1000,
                    'unit_price' => 320,
                ],
            ],
            $admin->id,
        );

        $draftOrder->update([
            'created_at' => now()->subDays(4)->setTime(9, 15),
            'updated_at' => now()->subDays(4)->setTime(9, 15),
        ]);

        $cancelledOrder = $purchaseOrderService->createOrder(
            [
                'supplier_id' => $suppliers->get('Bogor Bakery Supply')?->id,
                'warehouse_id' => $warehouseId,
                'notes' => 'PO pastry dibatalkan karena supplier tutup sementara.',
            ],
            [
                [
                    'product_id' => $products->get('SNK-0001')?->id,
                    'qty_ordered' => 24,
                    'unit_price' => 9000,
                ],
                [
                    'product_id' => $products->get('SNK-0002')?->id,
                    'qty_ordered' => 18,
                    'unit_price' => 10000,
                ],
            ],
            $admin->id,
        );
        $purchaseOrderService->placeOrder($cancelledOrder);
        $purchaseOrderService->cancelOrder($cancelledOrder);

        $cancelledOrder->update([
            'ordered_at' => now()->subDays(6)->setTime(10, 0),
            'created_at' => now()->subDays(6)->setTime(9, 0),
            'updated_at' => now()->subDays(5)->setTime(11, 0),
        ]);

        $partialOrder = $purchaseOrderService->createOrder(
            [
                'supplier_id' => $suppliers->get('PT Kopi Nusantara')?->id,
                'warehouse_id' => $warehouseId,
                'notes' => 'PO biji kopi untuk restock roasted beans mingguan.',
            ],
            [
                [
                    'product_id' => $products->get('BBK-0001')?->id,
                    'qty_ordered' => 15,
                    'unit_price' => 150000,
                ],
                [
                    'product_id' => $products->get('BBK-0002')?->id,
                    'qty_ordered' => 20,
                    'unit_price' => 95000,
                ],
            ],
            $admin->id,
        );
        $purchaseOrderService->placeOrder($partialOrder);

        $partialOrder->update([
            'ordered_at' => now()->subDays(3)->setTime(8, 30),
            'created_at' => now()->subDays(3)->setTime(8, 0),
            'updated_at' => now()->subDays(3)->setTime(8, 30),
        ]);

        $partialReceiving = $goodsReceivingService->receive(
            $partialOrder->fresh('items'),
            [
                [
                    'purchase_order_item_id' => $partialOrder->items[0]->id,
                    'qty_received' => 10,
                    'notes' => 'Sebagian arabika Gayo diterima lebih awal.',
                ],
                [
                    'purchase_order_item_id' => $partialOrder->items[1]->id,
                    'qty_received' => 12,
                    'notes' => 'Sebagian robusta diterima sesuai surat jalan pertama.',
                ],
            ],
            'Penerimaan pertama untuk PO restock biji kopi mingguan.',
            $cashier->id,
        );

        $partialReceiving->update([
            'received_at' => now()->subDays(2)->setTime(10, 15),
            'created_at' => now()->subDays(2)->setTime(10, 15),
            'updated_at' => now()->subDays(2)->setTime(10, 15),
        ]);

        $partialOrder->refresh();
        $partialOrder->update([
            'updated_at' => now()->subDays(2)->setTime(10, 15),
        ]);

        $completedOrder = $purchaseOrderService->createOrder(
            [
                'supplier_id' => $suppliers->get('CV Susu Segar Puncak')?->id,
                'warehouse_id' => $warehouseId,
                'notes' => 'PO lengkap susu, oat milk, dan gula aren untuk bar.',
            ],
            [
                [
                    'product_id' => $products->get('BBK-0003')?->id,
                    'qty_ordered' => 48,
                    'unit_price' => 17000,
                ],
                [
                    'product_id' => $products->get('BBK-0004')?->id,
                    'qty_ordered' => 24,
                    'unit_price' => 38000,
                ],
                [
                    'product_id' => $products->get('BBK-0005')?->id,
                    'qty_ordered' => 12,
                    'unit_price' => 28000,
                ],
            ],
            $admin->id,
        );
        $purchaseOrderService->placeOrder($completedOrder);

        $completedOrder->update([
            'ordered_at' => now()->subDays(2)->setTime(7, 45),
            'created_at' => now()->subDays(2)->setTime(7, 20),
            'updated_at' => now()->subDays(2)->setTime(7, 45),
        ]);

        $completedReceiving = $goodsReceivingService->receive(
            $completedOrder->fresh('items'),
            $completedOrder->items->map(fn (PurchaseOrderItem $item) => [
                'purchase_order_item_id' => $item->id,
                'qty_received' => $item->qty_ordered,
                'notes' => 'Diterima penuh dari supplier.',
            ])->all(),
            'Seluruh item diterima lengkap dan langsung masuk gudang.',
            $cashier->id,
        );

        $completedReceiving->update([
            'received_at' => now()->subDay()->setTime(11, 10),
            'created_at' => now()->subDay()->setTime(11, 10),
            'updated_at' => now()->subDay()->setTime(11, 10),
        ]);

        $completedOrder->refresh();
        $completedOrder->update([
            'completed_at' => now()->subDay()->setTime(11, 10),
            'updated_at' => now()->subDay()->setTime(11, 10),
        ]);

        $completedPayable = Payable::query()
            ->where('purchase_order_id', $completedOrder->id)
            ->first();

        if ($completedPayable) {
            $completedPayable->update([
                'paid' => 1000000,
                'status' => 'partial',
                'due_date' => now()->addDays(14)->toDateString(),
                'updated_at' => now()->subHours(12),
            ]);

            PayablePayment::create([
                'payable_id' => $completedPayable->id,
                'paid_at' => now()->subHours(12)->toDateString(),
                'amount' => 1000000,
                'method' => 'bank_transfer',
                'user_id' => $admin->id,
                'note' => 'Pembayaran termin pertama susu dan oat milk.',
                'created_at' => now()->subHours(12),
                'updated_at' => now()->subHours(12),
            ]);
        }

        $completedReceiving->load('items.purchaseOrderItem');

        $draftReturn = $supplierReturnService->createReturn(
            [
                'supplier_id' => $completedOrder->supplier_id,
                'goods_receiving_id' => $completedReceiving->id,
                'payable_id' => $completedPayable?->id,
                'notes' => 'Draft retur paper bag sobek, menunggu persetujuan supplier.',
            ],
            [
                [
                    'goods_receiving_item_id' => $completedReceiving->items->last()?->id,
                    'product_id' => $completedReceiving->items->last()?->product_id,
                    'qty_returned' => 1,
                    'unit_price' => $completedReceiving->items->last()?->purchaseOrderItem?->unit_price ?? 0,
                    'reason' => 'Kemasan penyok',
                    'notes' => 'Belum diproses, masih menunggu pickup.',
                ],
            ],
            $admin->id,
        );

        $draftReturn->update([
            'created_at' => now()->subHours(8),
            'updated_at' => now()->subHours(8),
        ]);

        $completedReturn = $supplierReturnService->createReturn(
            [
                'supplier_id' => $completedOrder->supplier_id,
                'goods_receiving_id' => $completedReceiving->id,
                'payable_id' => $completedPayable?->id,
                'notes' => 'Retur barang rusak dari batch susu dan oat milk.',
            ],
            [
                [
                    'goods_receiving_item_id' => $completedReceiving->items->first()?->id,
                    'product_id' => $completedReceiving->items->first()?->product_id,
                    'qty_returned' => 2,
                    'unit_price' => $completedReceiving->items->first()?->purchaseOrderItem?->unit_price ?? 0,
                    'reason' => 'Segel kemasan rusak',
                    'notes' => 'Dikembalikan saat inspeksi inbound.',
                ],
            ],
            $admin->id,
        );
        $supplierReturnService->complete($completedReturn, $admin->id);

        $completedReturn->update([
            'returned_at' => now()->subHours(6),
            'created_at' => now()->subHours(6),
            'updated_at' => now()->subHours(6),
        ]);
    }

    private function seedStockOpnames(User $admin, Collection $products): void
    {
        $stockMutationService = app(StockMutationService::class);
        $auditLogService = app(AuditLogService::class);
        $warehouseId = Warehouse::where('code', 'WH-TJH')->value('id');

        $draftOpname = StockOpname::create([
            'code' => 'SO-DRAFT-001',
            'warehouse_id' => $warehouseId,
            'status' => 'draft',
            'notes' => 'Sesi opname rak bahan baku dan kemasan, belum semua item dihitung.',
            'created_by' => $admin->id,
            'created_at' => now()->subHours(5),
            'updated_at' => now()->subHours(5),
        ]);

        $draftItems = [
            $products->get('BBK-0003'),
            $products->get('BBK-0005'),
            $products->get('BBK-0010'),
        ];

        foreach (collect($draftItems)->filter() as $product) {
            $draftOpname->items()->create([
                'product_id' => $product->id,
                'system_stock' => (int) $product->stock,
                'created_at' => now()->subHours(5),
                'updated_at' => now()->subHours(5),
            ]);
        }

        $finalizedAt = now()->subHours(2);
        $finalizedOpname = StockOpname::create([
            'code' => 'SO-FINAL-001',
            'warehouse_id' => $warehouseId,
            'status' => 'draft',
            'notes' => 'Opname gudang bahan baku untuk batch awal pekan.',
            'created_by' => $admin->id,
            'created_at' => now()->subHours(3),
            'updated_at' => now()->subHours(3),
        ]);

        $adjustments = collect([
            [
                'product' => $products->get('BBK-0003'),
                'physical_stock' => null,
                'adjustment' => -2,
                'reason' => 'Dua liter susu bocor saat bongkar muat.',
            ],
            [
                'product' => $products->get('BBK-0001'),
                'physical_stock' => null,
                'adjustment' => 1,
                'reason' => 'Temuan biji kopi terselip di rak roasting.',
            ],
            [
                'product' => $products->get('BBK-0009'),
                'physical_stock' => null,
                'adjustment' => 0,
                'reason' => null,
            ],
        ])->filter(fn (array $item) => $item['product'] instanceof Product)
            ->map(function (array $item) {
                $item['physical_stock'] = max(0, (int) $item['product']->stock + $item['adjustment']);

                return $item;
            });

        foreach ($adjustments as $row) {
            $systemStock = (int) $row['product']->stock;
            $difference = $row['physical_stock'] - $systemStock;

            $finalizedOpname->items()->create([
                'product_id' => $row['product']->id,
                'system_stock' => $systemStock,
                'physical_stock' => $row['physical_stock'],
                'difference' => $difference,
                'adjustment_reason' => $difference === 0 ? null : $row['reason'],
                'created_at' => now()->subHours(3),
                'updated_at' => now()->subHours(3),
            ]);
        }

        $finalizedOpname->load('items.product');

        DB::transaction(function () use ($finalizedOpname, $finalizedAt, $admin, $stockMutationService, $auditLogService) {
            foreach ($finalizedOpname->items as $item) {
                $product = $item->product()->lockForUpdate()->first();

                if (! $product || $item->physical_stock === null) {
                    continue;
                }

                $stockBefore = (int) $product->stock;
                $stockAfter = (int) $item->physical_stock;

                $product->update([
                    'stock' => $stockAfter,
                ]);

                $stockMutationService->recordStockOpnameAdjustment(
                    product: $product,
                    stockOpname: $finalizedOpname,
                    stockBefore: $stockBefore,
                    stockAfter: $stockAfter,
                    reason: $item->adjustment_reason,
                    userId: $admin->id,
                );
            }

            $finalizedOpname->update([
                'status' => 'finalized',
                'finalized_by' => $admin->id,
                'finalized_at' => $finalizedAt,
                'updated_at' => $finalizedAt,
            ]);

            $auditLogService->log(
                event: 'stock.opname.finalized',
                module: 'stock',
                auditable: $finalizedOpname,
                description: 'Stock opname difinalisasi.',
                before: ['status' => 'draft'],
                after: ['status' => 'finalized'],
                meta: [
                    'code' => $finalizedOpname->code,
                    'notes' => $finalizedOpname->notes,
                    'items' => $finalizedOpname->items->map(fn ($item) => [
                        'product_id' => $item->product_id,
                        'product_title' => $item->product?->title,
                        'stock_before' => (int) $item->system_stock,
                        'stock_after' => $item->physical_stock !== null ? (int) $item->physical_stock : null,
                        'difference' => $item->difference !== null ? (int) $item->difference : null,
                        'reason' => $item->adjustment_reason,
                        'reference' => $finalizedOpname->code,
                    ])->values()->all(),
                ],
                actor: $admin,
            );
        });
    }

    private function seedSupplementaryAuditLogs(User $admin, User $cashier, Collection $bankAccounts): void
    {
        $auditLogService = app(AuditLogService::class);

        $auditLogService->log(
            event: 'store.setting.updated',
            module: 'store_settings',
            auditable: ['target_label' => 'Store Profile'],
            description: 'Profil toko diperbarui.',
            before: [
                'store_name' => 'Toko Anda',
                'store_address' => 'Alamat belum diisi',
                'store_phone' => '',
                'store_email' => '',
                'store_website' => '',
                'store_city' => '',
                'store_logo_changed' => false,
            ],
            after: [
                'store_name' => Setting::get('store_name'),
                'store_address' => Setting::get('store_address'),
                'store_phone' => Setting::get('store_phone'),
                'store_email' => Setting::get('store_email'),
                'store_website' => Setting::get('store_website'),
                'store_city' => Setting::get('store_city'),
                'store_logo_changed' => false,
            ],
            actor: $admin,
        );

        foreach ($bankAccounts as $account) {
            $auditLogService->log(
                event: 'bank_account.created',
                module: 'bank_accounts',
                auditable: $account,
                description: 'Rekening bank ditambahkan.',
                after: [
                    'bank_name' => $account->bank_name,
                    'account_number_masked' => $auditLogService->maskAccountNumber($account->account_number),
                    'account_name' => $account->account_name,
                    'is_active' => (bool) $account->is_active,
                    'sort_order' => (int) $account->sort_order,
                ],
                actor: $admin,
            );
        }

        $auditLogService->log(
            event: 'bank_account.reordered',
            module: 'bank_accounts',
            auditable: ['target_label' => 'Bank Accounts'],
            description: 'Urutan rekening bank diperbarui.',
            before: [
                'order' => [
                    ['bank_name' => 'Banorte', 'sort_order' => 0],
                    ['bank_name' => 'BBVA', 'sort_order' => 1],
                    ['bank_name' => 'Santander', 'sort_order' => 2],
                ],
            ],
            after: [
                'order' => $bankAccounts->sortBy('sort_order')->values()->map(fn (BankAccount $account) => [
                    'bank_name' => $account->bank_name,
                    'sort_order' => (int) $account->sort_order,
                ])->all(),
            ],
            actor: $admin,
        );

        $auditLogService->log(
            event: 'payment.setting.updated',
            module: 'payment_settings',
            auditable: PaymentSetting::first(),
            description: 'Konfigurasi payment gateway diperbarui.',
            before: [
                'default_gateway' => 'cash',
                'bank_transfer_enabled' => false,
                'midtrans_enabled' => false,
                'midtrans_production' => false,
                'xendit_enabled' => false,
                'xendit_production' => false,
            ],
            after: [
                'default_gateway' => 'cash',
                'bank_transfer_enabled' => true,
                'midtrans_enabled' => false,
                'midtrans_production' => false,
                'xendit_enabled' => false,
                'xendit_production' => false,
            ],
            actor: $admin,
        );

        $auditLogService->log(
            event: 'cashier.shift.reviewed',
            module: 'cashier_shifts',
            auditable: ['target_label' => 'Shift Kasir Aktif'],
            description: 'Supervisor meninjau ringkasan shift kasir aktif.',
            meta: [
                'reviewed_by' => $admin->name,
                'cashier' => $cashier->name,
                'reviewed_at' => now()->subHour()->toIso8601String(),
            ],
            actor: $admin,
        );
    }
}
