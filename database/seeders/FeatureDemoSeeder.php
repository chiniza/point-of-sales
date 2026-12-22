<?php

namespace Database\Seeders;

use App\Models\BankAccount;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerCampaign;
use App\Models\CustomerCampaignLog;
use App\Models\CustomerSegment;
use App\Models\CustomerSegmentMembership;
use App\Models\DiningTable;
use App\Models\DiscountApprovalLog;
use App\Models\LoyaltyPointHistory;
use App\Models\Outlet;
use App\Models\PriceList;
use App\Models\PricingRule;
use App\Models\PricingRuleBuyGetItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductWarehouse;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockTransferService;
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
class FeatureDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! $this->requiredTablesExist()) {
            $this->command?->warn('Se omite FeatureDemoSeeder porque no existen las tablas requeridas.');

            return;
        }

        $this->resetFeatureData();

        $admin = User::where('email', 'arya@gmail.com')->first() ?? User::first();
        $cashier = User::where('email', 'cashier@gmail.com')->first() ?? $admin;

        if (! $admin || ! $cashier) {
            $this->command?->warn('Se omite FeatureDemoSeeder porque faltan los usuarios de ejemplo.');

            return;
        }

        $products = Product::orderBy('id')->get()->keyBy('barcode');
        $customers = Customer::orderBy('id')->get()->keyBy('name');

        if ($products->isEmpty() || $customers->isEmpty()) {
            $this->command?->warn('Se omite FeatureDemoSeeder porque faltan productos o clientes.');

            return;
        }

        $this->command?->info('Sembrando datos demo de funciones...');

        Auth::setUser($admin);

        try {
            $warehouses = $this->seedWarehouses($products);
            $this->seedUnits($products);
            $this->seedProductBatches($products, $warehouses);
            $this->seedCompositeProduct($products);
            $this->seedPricingRules($products);
            $this->seedPriceLists($products);
            $this->seedCustomerSegments($customers);
            $this->seedCustomerCampaigns($customers);
            $this->seedStockTransfers($products, $warehouses, $admin);
            $this->seedDiscountApprovalLogs($cashier, $admin);
            $this->seedLoyaltyPointHistory($customers);
            $this->seedSplitPayment();
            $this->syncGlobalStock();
        } finally {
            Auth::logout();
        }
    }

    private function seedSplitPayment(): void
    {
        if (! Schema::hasTable('transaction_tenders')) {
            return;
        }

        $transaction = Transaction::where('payment_method', 'cash')->oldest('id')->first();
        $bankAccount = BankAccount::active()->ordered()->first();

        if (! $transaction || ! $bankAccount || (int) $transaction->grand_total < 2) {
            return;
        }

        $cashAmount = intdiv((int) $transaction->grand_total, 2);
        $bankAmount = (int) $transaction->grand_total - $cashAmount;
        $transaction->tenders()->delete();
        $transaction->tenders()->createMany([
            [
                'method' => TransactionTender::METHOD_CASH,
                'amount' => $cashAmount,
                'cash_received' => $cashAmount,
                'change' => 0,
                'payment_status' => TransactionTender::STATUS_PAID,
                'paid_at' => now(),
            ],
            [
                'method' => TransactionTender::METHOD_BANK_TRANSFER,
                'amount' => $bankAmount,
                'bank_account_id' => $bankAccount->id,
                'payment_status' => TransactionTender::STATUS_PAID,
                'paid_at' => now(),
            ],
        ]);
        $transaction->update([
            'payment_method' => 'split',
            'payment_status' => 'paid',
            'cash' => $cashAmount,
            'change' => 0,
            'bank_account_id' => $bankAccount->id,
        ]);
    }

    private function syncGlobalStock(): void
    {
        Product::query()
            ->select('products.id')
            ->selectRaw('COALESCE(SUM(product_warehouse.stock), 0) AS pivot_total')
            ->leftJoin('product_warehouse', 'product_warehouse.product_id', '=', 'products.id')
            ->groupBy('products.id')
            ->get()
            ->each(fn ($product) => Product::whereKey($product->id)->update([
                'stock' => (int) $product->pivot_total,
            ]));
    }

    private function requiredTablesExist(): bool
    {
        return collect([
            'warehouses',
            'product_warehouse',
            'units',
            'product_units',
            'product_batches',
            'composite_product_items',
            'pricing_rules',
            'pricing_rule_qty_breaks',
            'pricing_rule_bundle_items',
            'pricing_rule_buy_get_items',
            'price_lists',
            'price_list_items',
            'customer_segments',
            'customer_segment_memberships',
            'customer_campaigns',
            'customer_campaign_logs',
            'stock_transfers',
            'stock_transfer_items',
            'discount_approval_logs',
            'loyalty_point_histories',
        ])->every(fn (string $table) => Schema::hasTable($table));
    }

    private function resetFeatureData(): void
    {
        Schema::disableForeignKeyConstraints();

        $tables = [
            'stock_transfer_items',
            'stock_transfers',
            'customer_campaign_logs',
            'customer_campaigns',
            'customer_segment_memberships',
            'customer_segments',
            'price_list_items',
            'price_lists',
            'pricing_rule_buy_get_items',
            'pricing_rule_bundle_items',
            'pricing_rule_qty_breaks',
            'pricing_rules',
            'composite_product_items',
            'product_batches',
            'product_units',
            'discount_approval_logs',
            'loyalty_point_histories',
        ];

        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->truncate();
            }
        }

        Schema::enableForeignKeyConstraints();
    }

    private function seedWarehouses(Collection $products): array
    {
        $principal = Warehouse::where('code', 'PRINCIPAL')->first();

        if (! $principal) {
            $principal = Warehouse::create([
                'code' => 'PRINCIPAL',
                'name' => 'Cocina y almacén central',
                'type' => 'main',
                'is_active' => true,
                'sort_order' => 0,
            ]);
        }

        // DatabaseSeeder crea PRINCIPAL antes de que existan los productos demo.
        // Asegura el pivote de almacén aunque PRINCIPAL ya exista.
        foreach ($products as $product) {
            ProductWarehouse::firstOrCreate(
                [
                    'product_id' => $product->id,
                    'warehouse_id' => $principal->id,
                ],
                ['stock' => max(0, (int) $product->stock)]
            );
        }

        $salesWarehouses = Warehouse::whereIn('code', ['WH-TJH', 'WH-CBN', 'WH-BGT'])
            ->get()
            ->keyBy('code');

        foreach ($salesWarehouses as $warehouse) {
            foreach ($products as $product) {
                ProductWarehouse::firstOrCreate(
                    ['product_id' => $product->id, 'warehouse_id' => $warehouse->id],
                    ['stock' => 25]
                );
            }
        }

        $this->command?->info('  - Almacenes listos (PRINCIPAL + 3 sucursales del café).');

        return [
            'principal' => $principal,
            'tjh' => $salesWarehouses->get('WH-TJH'),
            'cbn' => $salesWarehouses->get('WH-CBN'),
            'bgt' => $salesWarehouses->get('WH-BGT'),
        ];
    }

    private function seedUnits(Collection $products): void
    {
        $pcs = Unit::where('code', 'PCS')->first() ?? Unit::create(['code' => 'PCS', 'name' => 'Pieza', 'symbol' => 'pza']);
        $box = Unit::where('code', 'BOX')->first() ?? Unit::create(['code' => 'BOX', 'name' => 'Caja', 'symbol' => 'caja']);
        $karton = Unit::where('code', 'KARTON')->first() ?? Unit::create(['code' => 'KARTON', 'name' => 'Cartón', 'symbol' => 'ctn']);
        $liter = Unit::where('code', 'LITER')->first() ?? Unit::create(['code' => 'LITER', 'name' => 'Litro', 'symbol' => 'l']);

        $targets = [
            'BBK-0010' => ['base' => $pcs, 'alt' => $box, 'factor' => 50],
            'BBK-0011' => ['base' => $pcs, 'alt' => $box, 'factor' => 50],
            'BBK-0003' => ['base' => $liter, 'alt' => $karton, 'factor' => 12],
            'BBK-0004' => ['base' => $liter, 'alt' => $karton, 'factor' => 6],
        ];

        foreach ($targets as $barcode => $cfg) {
            $product = $products->get($barcode);

            if (! $product) {
                continue;
            }

            $product->units()->syncWithoutDetaching([
                $cfg['base']->id => [
                    'is_base' => true,
                    'conversion_factor' => 1,
                    'buy_price' => $product->buy_price,
                    'sell_price' => $product->sell_price,
                    'barcode' => $product->barcode,
                    'sku_suffix' => null,
                ],
                $cfg['alt']->id => [
                    'is_base' => false,
                    'conversion_factor' => $cfg['factor'],
                    'buy_price' => $product->buy_price * $cfg['factor'],
                    'sell_price' => $product->sell_price * $cfg['factor'],
                    'barcode' => $product->barcode.'-'.$cfg['alt']->code,
                    'sku_suffix' => $cfg['alt']->code,
                ],
            ]);
        }

        $this->command?->info('  - Unidades asociadas (vaso por caja, leche por cartón).');
    }

    private function seedProductBatches(Collection $products, array $warehouses): void
    {
        $targets = [
            'BBK-0001' => ['BATCH-GAYO-001', now()->addMonths(6)->toDateString()],
            'BBK-0003' => ['BATCH-SUSU-001', now()->addDays(10)->toDateString()],
            'BBK-0004' => ['BATCH-OAT-001', now()->addDays(20)->toDateString()],
            'SNK-0001' => ['BATCH-CROISSANT-001', now()->addDays(2)->toDateString()],
        ];

        foreach ($targets as $barcode => [$batchNumber, $expiredAt]) {
            $product = $products->get($barcode);

            if (! $product) {
                continue;
            }

            ProductBatch::create([
                'product_id' => $product->id,
                'warehouse_id' => $warehouses['principal']->id,
                'batch_number' => $batchNumber,
                'expired_at' => $expiredAt,
                'received_at' => now()->subDays(14)->toDateString(),
                'stock' => (int) floor($product->stock / 2),
            ]);
        }

        $this->command?->info('  - Lotes de producto sembrados (incl. leche y repostería por caducar).');
    }

    private function seedCompositeProduct(Collection $products): void
    {
        $nasiGoreng = $products->get('MKN-0001');
        $beras = $products->get('BBK-0007');
        $telur = $products->get('BBK-0008');
        $minyak = $products->get('BBK-0009');

        if (! $nasiGoreng || ! $beras || ! $telur || ! $minyak) {
            return;
        }

        $nasiGoreng->update(['is_composite' => true]);

        $nasiGoreng->components()->sync([
            $beras->id => ['qty' => 1],
            $telur->id => ['qty' => 1],
            $minyak->id => ['qty' => 1],
        ]);

        $this->command?->info('  - Producto compuesto (Nasi Goreng Kampung) creado.');
    }



    private function seedPricingRules(Collection $products): void
    {
        $signature = $products->get('KOP-0003');
        $croissant = $products->get('SNK-0001');

        if ($signature) {
            PricingRule::create([
                'name' => 'Ngopi Pagi 10%',
                'kind' => PricingRule::KIND_STANDARD_DISCOUNT,
                'is_active' => true,
                'priority' => 10,
                'target_type' => PricingRule::TARGET_PRODUCT,
                'product_id' => $signature->id,
                'category_id' => null,
                'customer_scope' => PricingRule::SCOPE_ALL,
                'eligible_loyalty_tiers' => null,
                'discount_type' => PricingRule::TYPE_PERCENTAGE,
                'discount_value' => 10,
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonths(3),
                'preview_quantity_multiplier' => 1,
                'notes' => 'Demo: diskon kopi susu gula aren sebelum jam 10.',
                'created_by' => auth()->id(),
            ]);
        }

        if ($croissant) {
            $rule = PricingRule::create([
                'name' => 'Beli 3 Pastry Lebih Hemat',
                'kind' => PricingRule::KIND_QTY_BREAK,
                'is_active' => true,
                'priority' => 20,
                'target_type' => PricingRule::TARGET_PRODUCT,
                'product_id' => $croissant->id,
                'category_id' => null,
                'customer_scope' => PricingRule::SCOPE_ALL,
                'eligible_loyalty_tiers' => null,
                'discount_type' => PricingRule::TYPE_PERCENTAGE,
                'discount_value' => 0,
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonths(3),
                'preview_quantity_multiplier' => 1,
                'notes' => 'Demo: qty break pastry untuk sharing.',
                'created_by' => auth()->id(),
            ]);

            $rule->qtyBreaks()->createMany([
                ['min_qty' => 3, 'discount_type' => PricingRule::TYPE_PERCENTAGE, 'discount_value' => 5, 'sort_order' => 1],
                ['min_qty' => 6, 'discount_type' => PricingRule::TYPE_PERCENTAGE, 'discount_value' => 10, 'sort_order' => 2],
            ]);
        }

        if ($signature && $croissant) {
            $rule = PricingRule::create([
                'name' => 'Bundle Kopi Susu + Croissant',
                'kind' => PricingRule::KIND_BUNDLE_PRICE,
                'is_active' => true,
                'priority' => 30,
                'target_type' => PricingRule::TARGET_ALL,
                'product_id' => null,
                'category_id' => null,
                'customer_scope' => PricingRule::SCOPE_ALL,
                'eligible_loyalty_tiers' => null,
                'discount_type' => PricingRule::TYPE_FIXED_PRICE,
                'discount_value' => 42000,
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonths(3),
                'preview_quantity_multiplier' => 1,
                'notes' => 'Demo: paket sarapan kopi susu dan croissant.',
                'created_by' => auth()->id(),
            ]);

            $rule->bundleItems()->createMany([
                ['product_id' => $signature->id, 'quantity' => 1, 'sort_order' => 1],
                ['product_id' => $croissant->id, 'quantity' => 1, 'sort_order' => 2],
            ]);

            $buyGet = PricingRule::create([
                'name' => 'Beli 2 Kopi Susu Gratis Croissant',
                'kind' => PricingRule::KIND_BUY_X_GET_Y,
                'is_active' => true,
                'priority' => 40,
                'target_type' => PricingRule::TARGET_PRODUCT,
                'product_id' => $signature->id,
                'category_id' => null,
                'customer_scope' => PricingRule::SCOPE_ALL,
                'eligible_loyalty_tiers' => null,
                'discount_type' => PricingRule::TYPE_FIXED_AMOUNT,
                'discount_value' => 0,
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonths(3),
                'preview_quantity_multiplier' => 1,
                'notes' => 'Demo: buy x get y paket ngopi bareng.',
                'created_by' => auth()->id(),
            ]);

            $buyGet->buyGetItems()->createMany([
                ['product_id' => $signature->id, 'role' => PricingRuleBuyGetItem::ROLE_BUY, 'quantity' => 2, 'sort_order' => 1],
                ['product_id' => $croissant->id, 'role' => PricingRuleBuyGetItem::ROLE_GET, 'quantity' => 1, 'sort_order' => 2],
            ]);
        }

        $this->command?->info('  - Reglas de precios sembradas (café mañanero, descuento por cantidad, paquete, compra y llévate).');
    }

    private function seedPriceLists(Collection $products): void
    {
        $list = PriceList::create([
            'name' => 'Harga Reseller Biji Kopi',
            'slug' => 'harga-reseller-biji-kopi',
            'customer_scope' => 'all',
            'customer_segment_id' => null,
            'is_active' => true,
            'priority' => 1,
            'notes' => 'Demo: harga reseller untuk biji kopi dan house blend.',
        ]);

        foreach (['RTL-0001', 'BBK-0001', 'BBK-0002'] as $barcode) {
            $product = $products->get($barcode);

            if (! $product) {
                continue;
            }

            $list->items()->create([
                'product_id' => $product->id,
                'price' => (int) round($product->sell_price * 0.85),
            ]);
        }

        $this->command?->info('  - Lista de precios sembrada (precio de reventa de café en grano).');
    }

    private function seedCustomerSegments(Collection $customers): void
    {
        $regulars = CustomerSegment::create([
            'name' => 'Langganan Ngopi',
            'slug' => 'langganan-ngopi',
            'type' => CustomerSegment::TYPE_MANUAL,
            'is_active' => true,
            'description' => 'Demo: segmen manual pelanggan langganan harian.',
            'auto_rule_type' => null,
            'rule_config' => [],
        ]);

        $highSpender = CustomerSegment::create([
            'name' => 'Pembelanja Tinggi',
            'slug' => 'pembelanja-tinggi',
            'type' => CustomerSegment::TYPE_AUTO,
            'is_active' => true,
            'description' => 'Demo: segmen otomatis berdasarkan total belanja.',
            'auto_rule_type' => CustomerSegment::RULE_SPENDING,
            'rule_config' => ['min_total_spent' => 1000000],
        ]);

        $regularCustomer = $customers->get('Andi Nugraha');
        $highSpenderCustomer = $customers->get('Gina Putri');

        if ($regularCustomer) {
            CustomerSegmentMembership::create([
                'customer_id' => $regularCustomer->id,
                'customer_segment_id' => $regulars->id,
                'source' => CustomerSegmentMembership::SOURCE_MANUAL,
                'matched_at' => now(),
            ]);
        }

        if ($highSpenderCustomer) {
            CustomerSegmentMembership::create([
                'customer_id' => $highSpenderCustomer->id,
                'customer_segment_id' => $highSpender->id,
                'source' => CustomerSegmentMembership::SOURCE_AUTO,
                'matched_at' => now(),
            ]);
        }

        $this->command?->info('  - Segmentos de clientes sembrados.');
    }

    private function seedCustomerCampaigns(Collection $customers): void
    {
        $campaign = CustomerCampaign::create([
            'name' => 'Promo Ngopi Sore',
            'type' => CustomerCampaign::TYPE_PROMO_BROADCAST,
            'status' => CustomerCampaign::STATUS_READY,
            'channel' => CustomerCampaign::CHANNEL_INTERNAL,
            'context_key' => 'promo-ngopi-sore-'.now()->format('Ymd'),
            'audience_filters' => ['segment' => 'langganan-ngopi'],
            'audience_snapshot' => $customers->take(2)->pluck('id')->all(),
            'message_template' => 'Halo {name}, ada promo ngopi sore di Cafeatrya. Tunjukkan pesan ini di kasir ya!',
            'processed_at' => null,
            'created_by' => auth()->id(),
        ]);

        foreach ($customers->take(2) as $customer) {
            CustomerCampaignLog::create([
                'customer_campaign_id' => $campaign->id,
                'customer_id' => $customer->id,
                'transaction_id' => null,
                'receivable_id' => null,
                'channel' => CustomerCampaign::CHANNEL_INTERNAL,
                'status' => CustomerCampaignLog::STATUS_PENDING,
                'payload' => ['name' => $customer->name],
                'sent_at' => null,
            ]);
        }

        $this->command?->info('  - Campañas de clientes sembradas.');
    }

    private function seedStockTransfers(Collection $products, array $warehouses, User $admin): void
    {
        $service = app(StockTransferService::class);

        $targets = [
            'BBK-0001' => 4,
            'BBK-0003' => 24,
            'BBK-0010' => 500,
        ];

        $items = [];
        foreach ($targets as $barcode => $qty) {
            $product = $products->get($barcode);

            if ($product) {
                $items[] = ['product_id' => $product->id, 'qty' => $qty];
            }
        }

        if (empty($items) || ! $warehouses['cbn']) {
            return;
        }

        $transfer = $service->createDraft([
            'source_warehouse_id' => $warehouses['principal']->id,
            'destination_warehouse_id' => $warehouses['cbn']->id,
            'notes' => 'Demo: kiriman biji kopi, susu, dan cup ke Cafeatrya Cibinong.',
        ], $items, $admin->id);

        $service->send($transfer, $admin->id);
        $service->receive($transfer, $admin->id);

        $this->command?->info('  - Traspaso de existencia completado (PRINCIPAL → WH-CBN).');
    }


    private function seedDiscountApprovalLogs(User $cashier, User $admin): void
    {
        $transaction = Transaction::orderBy('id')->first();

        if (! $transaction) {
            return;
        }

        DiscountApprovalLog::create([
            'transaction_id' => $transaction->id,
            'cashier_id' => $cashier->id,
            'requested_discount' => 5000,
            'status' => 'approved',
            'responded_by' => $admin->id,
            'responded_at' => now(),
            'notes' => 'Demo: diskon disetujui supervisor.',
        ]);

        $this->command?->info('  - Registro de aprobación de descuentos sembrado.');
    }

    private function seedLoyaltyPointHistory(Collection $customers): void
    {
        $customer = $customers->get('Andi Nugraha');

        if (! $customer) {
            return;
        }

        LoyaltyPointHistory::create([
            'customer_id' => $customer->id,
            'transaction_id' => null,
            'type' => LoyaltyPointHistory::TYPE_EARN,
            'points_delta' => 50,
            'balance_after' => $customer->loyalty_points + 50,
            'amount_delta' => 500000,
            'reference' => 'Demo earn',
            'notes' => 'Demo: riwayat poin loyalty kunjungan akhir pekan.',
        ]);

        $this->command?->info('  - Historial de puntos de lealtad sembrado.');
    }
}
