<?php

namespace Tests\Feature\Api;

use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Customer;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * API de lo nuevo TMHC: precios por lista + SAT, cliente fiscal/crédito,
 * cotizaciones, CFDI/autofactura, comisiones, metas, envíos y crédito POS.
 */
class MexicoApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    private Warehouse $warehouse;

    private PriceList $menudeo;

    private PriceList $mayoreo;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cfdi.emisor.rfc' => 'TMH010101AAA']);
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();

        $category = $this->category = Category::create(['name' => 'Equipo', 'image' => '', 'description' => '']);
        $this->warehouse = Warehouse::create([
            'code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'main',
            'is_active' => true, 'sort_order' => 0,
        ]);
        $this->product = Product::create([
            'title' => 'Silla de ruedas', 'barcode' => 'MX-1', 'sku' => 'MX-1', 'image' => '',
            'description' => '', 'buy_price' => 500, 'sell_price' => 1160, 'stock' => 20,
            'category_id' => $category->id, 'tax_rate' => 16,
        ]);
        $this->warehouse->products()->attach($this->product->id, ['stock' => 20]);
        $this->menudeo = PriceList::firstOrCreate(['slug' => 'menudeo'], ['name' => 'Menudeo', 'customer_scope' => 'all', 'is_active' => true, 'priority' => -100]);
        $this->mayoreo = PriceList::firstOrCreate(['slug' => 'mayoreo'], ['name' => 'Mayoreo', 'customer_scope' => 'segment', 'is_active' => true, 'priority' => 100]);
    }

    private function auth(array $abilities = ['*']): void
    {
        Sanctum::actingAs($this->admin, $abilities);
    }

    private function openShift(): void
    {
        CashierShift::create([
            'user_id' => $this->admin->id, 'opened_by' => $this->admin->id,
            'warehouse_id' => $this->warehouse->id, 'opened_at' => now(),
            'opening_cash' => 500, 'expected_cash' => 500, 'status' => 'open',
        ]);
    }

    private function paidTransaction(string $invoice, int $total = 1160, ?Customer $customer = null, ?User $salesperson = null): Transaction
    {
        $transaction = Transaction::create([
            'cashier_id' => $this->admin->id, 'salesperson_id' => $salesperson?->id, 'warehouse_id' => $this->warehouse->id,
            'customer_id' => $customer?->id, 'invoice' => $invoice,
            'cash' => $total, 'change' => 0, 'discount' => 0, 'grand_total' => $total,
            'payment_method' => 'cash', 'payment_status' => 'paid',
            'tax_rate' => 16, 'tax_total' => 160,
        ]);
        $transaction->details()->create([
            'product_id' => $this->product->id, 'qty' => 1,
            'unit_price' => $total, 'price' => $total, 'discount_total' => 0,
        ]);

        return $transaction;
    }

    public function test_product_api_sat_fields_and_price_list_prices(): void
    {
        $this->auth();
        $response = $this->postJson('/api/v1/products', [
            'title' => 'Andadera', 'barcode' => 'MX-2', 'category_id' => $this->category->id, 'buy_price' => 300, 'sell_price' => 580,
            'sat_clave_prod_serv' => '42211500', 'sat_clave_unidad' => 'h87', 'sat_objeto_imp' => '02',
            'price_list_prices' => [(string) $this->menudeo->id => 580, (string) $this->mayoreo->id => 464],
        ]);
        $response->assertCreated()
            ->assertJsonPath('data.sat_clave_prod_serv', '42211500')
            ->assertJsonPath('data.sat_clave_unidad', 'H87')
            ->assertJsonPath("data.price_list_prices.{$this->mayoreo->id}", 464);
        $id = $response->json('data.id');
        $this->assertDatabaseHas('price_list_items', ['product_id' => $id, 'price_list_id' => $this->mayoreo->id, 'price' => 464]);

        // null borra el renglón de la lista
        $this->putJson("/api/v1/products/{$id}", [
            'price_list_prices' => [(string) $this->mayoreo->id => null],
        ])->assertOk();
        $this->assertDatabaseMissing('price_list_items', ['product_id' => $id, 'price_list_id' => $this->mayoreo->id]);

        $this->getJson("/api/v1/products/{$id}")->assertOk()
            ->assertJsonPath("data.price_list_prices.{$this->menudeo->id}", 580);
    }

    public function test_customer_api_price_list_credit_and_fiscal_data(): void
    {
        $this->auth();
        $this->postJson('/api/v1/customers', [
            'name' => 'Clínica Sur', 'no_telp' => '8111111111',
            'price_list_id' => $this->mayoreo->id, 'credit_limit' => 50000,
            'rfc' => 'csu010101aaa', 'razon_social' => 'Clínica Sur SA de CV',
            'regimen_fiscal' => '601', 'uso_cfdi' => 'G03',
            'codigo_postal_fiscal' => '64859', 'email_facturacion' => 'facturas@clinica.mx',
        ])->assertCreated()
            ->assertJsonPath('data.price_list.slug', 'mayoreo')
            ->assertJsonPath('data.credit_limit', 50000)
            ->assertJsonPath('data.rfc', 'CSU010101AAA')
            ->assertJsonPath('data.allows_credit', true)
            ->assertJsonPath('data.outstanding_credit', 0);

        $publico = Customer::create(['name' => 'Venta a Público', 'no_telp' => '8100000000', 'address' => '', 'rfc' => 'XAXX010101000']);
        $this->getJson("/api/v1/customers/{$publico->id}")->assertOk()
            ->assertJsonPath('data.allows_credit', false);
    }

    public function test_quotation_crud_status_and_convert(): void
    {
        $this->auth();
        $this->openShift();
        $customer = Customer::create(['name' => 'Registrado', 'no_telp' => '8122222222', 'address' => 'Mty', 'price_list_id' => $this->mayoreo->id]);
        $this->mayoreo->items()->create(['product_id' => $this->product->id, 'price' => 928]);

        $id = $this->postJson('/api/v1/quotations', [
            'customer_id' => $customer->id,
            'items' => [['product_id' => $this->product->id, 'qty' => 2]],
        ])->assertCreated()
            ->assertJsonPath('data.total', 1856) // precio mayoreo
            ->assertJsonPath('data.status', 'borrador')
            ->json('data.id');

        $this->putJson("/api/v1/quotations/{$id}", [
            'customer_id' => $customer->id,
            'items' => [['product_id' => $this->product->id, 'qty' => 1, 'unit_price' => 1000]],
        ])->assertOk()->assertJsonPath('data.total', 1000);

        $this->patchJson("/api/v1/quotations/{$id}/status", ['status' => 'aceptada'])
            ->assertOk()->assertJsonPath('data.status', 'aceptada');

        // Convertir carga el carrito; 'convertida' la marca el checkout al cobrar.
        $this->postJson("/api/v1/quotations/{$id}/convert")->assertOk()
            ->assertJsonPath('data.quotation.status', 'aceptada')
            ->assertJsonPath('data.cart_items', 1);
        $this->assertDatabaseHas('carts', ['cashier_id' => $this->admin->id, 'product_id' => $this->product->id]);

        // Una convertida no se borra
        $converted = Quotation::create(['folio' => 'COT-CONV', 'status' => 'convertida', 'total' => 0]);
        $this->deleteJson("/api/v1/quotations/{$converted->id}")->assertStatus(422);

        $other = Quotation::create(['folio' => 'COT-X', 'status' => 'borrador', 'total' => 0]);
        $this->deleteJson("/api/v1/quotations/{$other->id}")->assertNoContent();
        $this->getJson('/api/v1/quotations')->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_quotation_requires_ability(): void
    {
        $this->auth(['products-access']);
        $this->getJson('/api/v1/quotations')->assertForbidden();
    }

    public function test_cfdi_invoice_global_cancel_and_rep_via_api(): void
    {
        $this->auth();
        $transaction = $this->paidTransaction('INV-MX-1');

        $this->getJson('/api/v1/cfdi/pending-transactions')->assertOk()
            ->assertJsonPath('data.0.invoice', 'INV-MX-1');
        $this->getJson('/api/v1/cfdi/catalogs')->assertOk()
            ->assertJsonPath('data.regimenes.601', 'General de Ley Personas Morales');

        $id = $this->postJson('/api/v1/cfdi', [
            'transaction_id' => $transaction->id, 'rfc' => 'CSU010101AAA',
            'nombre' => 'CLINICA SUR SA DE CV', 'regimen' => '601', 'cp' => '64859',
            'uso_cfdi' => 'G03', 'metodo_pago' => 'PPD',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pendiente_timbrar')
            ->assertJsonPath('data.metodo_pago', 'PPD')
            ->assertJsonPath('data.has_xml', true)
            ->json('data.id');

        $this->get("/api/v1/cfdi/{$id}/xml")->assertOk()
            ->assertHeader('Content-Type', 'application/xml');

        // REP sobre factura sin timbrar: se rechaza (el IdDocumento
        // del complemento exige el UUID de la factura relacionada).
        $this->postJson("/api/v1/cfdi/{$id}/payment", [
            'monto' => 580, 'forma_pago' => '03',
        ])->assertStatus(422)->assertJsonValidationErrors('factura');

        // Ya timbrada (UUID simulado en BD), el REP parcial sí se crea.
        \App\Models\CfdiInvoice::whereKey($id)->update([
            'status' => 'timbrada',
            'uuid' => '12345678-1234-1234-1234-1234567890ab',
        ]);
        $repId = $this->postJson("/api/v1/cfdi/{$id}/payment", [
            'monto' => 580, 'forma_pago' => '03',
        ])->assertCreated()->assertJsonPath('data.tipo', 'P')->json('data.id');

        // Con REP vivo no se cancela la factura relacionada.
        $this->postJson("/api/v1/cfdi/{$id}/cancel", ['motivo' => '02'])
            ->assertStatus(422)->assertJsonValidationErrors('factura');
        // Cancelar el REP (sin timbrar, local) libera la factura.
        $this->postJson("/api/v1/cfdi/{$repId}/cancel", ['motivo' => '02'])
            ->assertOk()->assertJsonPath('data.status', 'cancelada');

        // Timbrada sin PAC: la cancelación ante el SAT se rechaza.
        $this->postJson("/api/v1/cfdi/{$id}/cancel", ['motivo' => '02'])
            ->assertStatus(422)->assertJsonValidationErrors('pac');

        // Global del día con otro ticket
        $this->paidTransaction('INV-MX-2');
        $this->postJson('/api/v1/cfdi/global', ['fecha' => now()->toDateString()])
            ->assertCreated()->assertJsonPath('data.es_global', true);

        $this->getJson('/api/v1/cfdi?status=cancelada')->assertOk()
            ->assertJsonPath('meta.total', 1); // el REP anulado localmente
    }

    public function test_autofactura_public_api(): void
    {
        $this->paidTransaction('INV-MX-AUTO', 1160);

        $this->getJson('/api/v1/autofactura')->assertOk()->assertJsonPath('data.dias', 30);
        $this->postJson('/api/v1/autofactura', [
            'folio_ticket' => 'INV-MX-AUTO', 'total' => 999,
            'rfc' => 'CSU010101AAA', 'nombre' => 'CLINICA SUR', 'regimen' => '601',
            'cp' => '64859', 'uso_cfdi' => 'G03',
        ])->assertStatus(422)->assertJsonValidationErrors('folio_ticket');

        $this->postJson('/api/v1/autofactura', [
            'folio_ticket' => 'INV-MX-AUTO', 'total' => 1160,
            'rfc' => 'CSU010101AAA', 'nombre' => 'CLINICA SUR', 'regimen' => '601',
            'cp' => '64859', 'uso_cfdi' => 'G03',
        ])->assertCreated()->assertJsonPath('data.receptor.rfc', 'CSU010101AAA');
    }

    public function test_commissions_report_rates_and_sale_split(): void
    {
        $this->auth();
        $seller = User::factory()->create(['name' => 'Vendedora', 'commission_rate' => 2.5]);
        $transaction = $this->paidTransaction('INV-MX-COM', 1160, null, $seller);

        $report = $this->getJson('/api/v1/reports/commissions')->assertOk();
        $row = collect($report->json('data.rows'))->firstWhere('id', $seller->id);
        $this->assertNotNull($row);
        $this->assertEquals(1000.0, $row['commissionable']); // 1160 - IVA
        $this->assertEquals(25.0, $row['commission']);

        $this->putJson('/api/v1/reports/commissions/rates', [
            'rates' => [['id' => $seller->id, 'commission_rate' => 3]],
        ])->assertOk();
        $this->assertEquals(3.0, (float) $seller->fresh()->commission_rate);

        $this->postJson("/api/v1/reports/commissions/transactions/{$transaction->id}", [
            'splits' => [['user_id' => $seller->id, 'share_percent' => 60]],
        ])->assertStatus(422);

        $this->postJson("/api/v1/reports/commissions/transactions/{$transaction->id}", [
            'splits' => [
                ['user_id' => $seller->id, 'share_percent' => 60],
                ['user_id' => $this->admin->id, 'share_percent' => 40],
            ],
        ])->assertOk()->assertJsonCount(2, 'data.splits');
    }

    public function test_seller_targets_via_settings_target(): void
    {
        $this->auth();
        $seller = User::factory()->create(['name' => 'Vendedor Meta']);
        $this->paidTransaction('INV-MX-META', 1160, null, $seller);

        $this->postJson('/api/v1/settings/target', [
            'targets' => [['id' => $seller->id, 'monthly_sales_target' => 2000]],
        ])->assertOk();
        $row = collect($this->getJson('/api/v1/settings/target')->assertOk()->json('data.sellers'))
            ->firstWhere('id', $seller->id);
        $this->assertEquals(2000.0, $row['target']);
        $this->assertEquals(1160.0, $row['sold']); // meta de vendedor con IVA, sin envío
        $this->assertEquals(58.0, $row['percent']);

        // Formato legacy sigue funcionando
        $this->postJson('/api/v1/settings/target', ['monthly_sales_target' => 500000])
            ->assertOk()->assertJsonPath('data.settings.monthly_sales_target', '500000');
    }

    public function test_delivery_update_and_destinations_ranking(): void
    {
        $this->auth();
        $transaction = $this->paidTransaction('INV-MX-ENV');
        $transaction->update(['order_type' => 'delivery']);

        $this->patchJson("/api/v1/transactions/{$transaction->id}/delivery", [
            'delivery_type' => 'parcel', 'courier' => 'Estafeta', 'tracking_number' => 'GUIA123',
            'recipient_name' => 'Cliente', 'recipient_phone' => '8112345678',
            'delivery_street' => 'Av. Alfonso Reyes 318', 'delivery_colonia' => 'Contry',
            'delivery_municipio' => 'Monterrey', 'delivery_estado' => 'Nuevo León', 'delivery_cp' => '64859',
        ])->assertOk()
            ->assertJsonPath('data.delivery.tracking_number', 'GUIA123')
            ->assertJsonPath('data.delivery.delivery_municipio', 'Monterrey');

        $this->getJson('/api/v1/reports/delivery-destinations')->assertOk()
            ->assertJsonPath('data.municipios.0.name', 'Monterrey')
            ->assertJsonPath('data.municipios.0.orders', 1)
            ->assertJsonPath('data.by_type.0.type', 'parcel');
    }

    public function test_pos_checkout_credit_only_for_registered_customers(): void
    {
        $this->auth();
        $this->openShift();
        $publico = Customer::create(['name' => 'Venta a Público', 'no_telp' => '8100000001', 'address' => '', 'rfc' => 'XAXX010101000']);
        $limitado = Customer::create(['name' => 'Limitado', 'no_telp' => '8133333333', 'address' => 'Mty', 'rfc' => 'ABC010101AAB', 'credit_limit' => 100]);
        $registrado = Customer::create(['name' => 'Registrado', 'no_telp' => '8144444444', 'address' => 'Mty', 'rfc' => 'DEF010101AAB', 'credit_limit' => 100000]);

        foreach ([$publico, $limitado] as $customer) {
            $this->postJson('/api/v1/pos/cart', ['product_id' => $this->product->id, 'qty' => 1])->assertSuccessful();
            $this->postJson('/api/v1/pos/checkout', [
                'payment_method' => 'pay_later', 'customer_id' => $customer->id,
                'due_date' => now()->addDays(7)->toDateString(),
                'salesperson_id' => $this->admin->id,
            ])->assertStatus(422);
            $this->deleteJson('/api/v1/pos/cart')->assertSuccessful();
        }
        $this->assertDatabaseCount('transactions', 0);

        $this->postJson('/api/v1/pos/cart', ['product_id' => $this->product->id, 'qty' => 1])->assertSuccessful();
        $this->postJson('/api/v1/pos/checkout', [
            'payment_method' => 'pay_later', 'customer_id' => $registrado->id,
            'due_date' => now()->addDays(7)->toDateString(),
            'salesperson_id' => $this->admin->id,
            'order_type' => 'delivery', 'delivery_type' => 'local',
            'recipient_name' => 'Registrado', 'recipient_phone' => '8144444444',
            'delivery_street' => 'Canadá 206', 'delivery_colonia' => 'Vista Hermosa',
            'delivery_municipio' => 'Monterrey',
        ])->assertSuccessful()
            ->assertJsonPath('data.salesperson_id', $this->admin->id)
            ->assertJsonPath('data.delivery.delivery_type', 'local');
    }
}
