<?php

namespace Tests\Feature\Cfdi;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Cfdi\CfdiInvoiceService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CfdiInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Transaction $transaction;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cfdi.emisor.rfc' => 'TMH010101AAA']);
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $admin->markEmailAsVerified();
        $this->actingAs($admin);

        $category = Category::create(['name' => 'Equipo', 'image' => '', 'description' => '']);
        $warehouse = Warehouse::create([
            'code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'branch',
            'is_active' => true, 'sort_order' => 0,
        ]);
        $customer = Customer::create([
            'name' => 'Cliente Prueba', 'no_telp' => '8112345678', 'address' => 'Monterrey',
        ]);
        $silla = Product::create([
            'title' => 'Silla de ruedas', 'barcode' => 'CFDI-1', 'sku' => 'CFDI-1', 'image' => '',
            'description' => '', 'buy_price' => 1000, 'sell_price' => 599, 'stock' => 5,
            'category_id' => $category->id, 'tax_rate' => 16,
            'sat_clave_prod_serv' => '42211500', 'sat_clave_unidad' => 'H87', 'sat_objeto_imp' => '02',
        ]);
        $medicina = Product::create([
            'title' => 'Medicamento', 'barcode' => 'CFDI-2', 'sku' => 'CFDI-2', 'image' => '',
            'description' => '', 'buy_price' => 500, 'sell_price' => 699, 'stock' => 5,
            'category_id' => $category->id, 'tax_rate' => 0,
        ]);

        $this->transaction = Transaction::create([
            'cashier_id' => $admin->id,
            'warehouse_id' => $warehouse->id,
            'customer_id' => $customer->id,
            'invoice' => 'INV-CFDI-1',
            'cash' => 1298, 'change' => 0, 'discount' => 0, 'grand_total' => 1298,
            'payment_method' => 'cash', 'payment_status' => 'paid',
            'tax_rate' => 16, 'tax_total' => 83,
        ]);
        $this->transaction->details()->createMany([
            ['product_id' => $silla->id, 'qty' => 1, 'unit_price' => 599, 'price' => 599, 'discount_total' => 0],
            ['product_id' => $medicina->id, 'qty' => 1, 'unit_price' => 699, 'price' => 699, 'discount_total' => 0],
        ]);
    }

    private function receptor(): array
    {
        return [
            'rfc' => 'XAXX010101000', 'nombre' => 'PUBLICO EN GENERAL',
            'regimen' => '616', 'cp' => '64620', 'uso_cfdi' => 'S01',
        ];
    }

    public function test_factura_individual_pendiente_de_timbrar_con_xml(): void
    {
        $invoice = app(CfdiInvoiceService::class)
            ->createFromTransaction($this->transaction, $this->receptor());

        $this->assertSame('pendiente_timbrar', $invoice->status);
        $this->assertNull($invoice->uuid);
        $this->assertSame(1298.0, (float) $invoice->total);
        $this->assertSame(82.62, (float) $invoice->total_impuestos_trasladados);
        $this->assertStringContainsString('cfdi:Comprobante', $invoice->xml);
        $this->assertStringContainsString('Version="4.0"', $invoice->xml);
        $this->assertStringContainsString('TasaOCuota="0.160000"', $invoice->xml);
        $this->assertStringContainsString('TasaOCuota="0.000000"', $invoice->xml);
        // Datos fiscales guardados en el cliente
        $this->assertSame('XAXX010101000', $this->transaction->customer->fresh()->rfc);
    }

    public function test_no_factura_dos_veces_la_misma_venta(): void
    {
        $service = app(CfdiInvoiceService::class);
        $service->createFromTransaction($this->transaction, $this->receptor());
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->createFromTransaction($this->transaction, $this->receptor());
    }

    public function test_factura_global_y_cancelacion_libera_tickets(): void
    {
        $service = app(CfdiInvoiceService::class);
        $global = $service->createGlobal(now()->toDateString());
        $this->assertTrue($global->es_global);
        $this->assertSame('XAXX010101000', $global->receptor_rfc);
        $this->assertSame(1298.0, (float) $global->total);
        $this->assertStringContainsString('InformacionGlobal', $global->xml);

        $service->cancel($global, '04');
        $this->assertSame('cancelada', $global->fresh()->status);
        // Tras cancelar la global, el ticket se puede facturar individual
        $invoice = $service->createFromTransaction($this->transaction, $this->receptor());
        $this->assertSame('pendiente_timbrar', $invoice->status);
    }

    public function test_complemento_de_pago_ppd(): void
    {
        $service = app(CfdiInvoiceService::class);
        $invoice = $service->createFromTransaction(
            $this->transaction, $this->receptor(), ['metodo_pago' => 'PPD']
        );
        $this->assertSame('99', $invoice->forma_pago);

        $rep = $service->registerPayment($invoice, ['monto' => 1298, 'forma_pago' => '03']);
        $this->assertSame('P', $rep->tipo);
        $this->assertStringContainsString('pago20:Pagos', $rep->xml);
        $this->assertStringContainsString('ImpSaldoInsoluto="0.00"', $rep->xml);
    }

    public function test_autofactura_publica(): void
    {
        $this->post(route('autofactura.store'), [
            'folio_ticket' => 'INV-CFDI-1', 'total' => 1298,
            ...$this->receptor(),
        ])->assertOk();
        $this->assertDatabaseHas('cfdi_invoices', ['transaction_id' => $this->transaction->id]);
    }
}
