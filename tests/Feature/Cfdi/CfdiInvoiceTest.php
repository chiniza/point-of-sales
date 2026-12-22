<?php

namespace Tests\Feature\Cfdi;

use App\Mail\CfdiTimbradaMail;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Cfdi\CfdiInvoiceService;
use App\Services\Cfdi\Pac\PacDriver;
use App\Services\Cfdi\Pac\PacManager;
use App\Services\ThermalPrintService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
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
        // RFC genérico NO se guarda en el cliente (pisaría sus datos
        // fiscales reales / el cliente Venta a Público).
        $this->assertNull($this->transaction->customer->fresh()->rfc);
    }

    public function test_no_factura_dos_veces_la_misma_venta(): void
    {
        $service = app(CfdiInvoiceService::class);
        $service->createFromTransaction($this->transaction, $this->receptor());
        $this->expectException(ValidationException::class);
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

        // El REP solo se emite sobre factura timbrada con UUID.
        $invoice->forceFill(['status' => 'timbrada', 'uuid' => '11111111-2222-3333-4444-555555555555'])->save();
        $rep = $service->registerPayment($invoice->fresh(), ['monto' => 1298, 'forma_pago' => '03']);
        $this->assertSame('P', $rep->tipo);
        $this->assertStringContainsString('pago20:Pagos', $rep->xml);
        $this->assertStringContainsString('ImpSaldoInsoluto="0.00"', $rep->xml);
        // Traslado por tasa separada (16% y 0%), sin tasa mezclada inventada.
        $this->assertStringContainsString('TasaOCuotaDR="0.160000"', $rep->xml);
        $this->assertStringContainsString('TasaOCuotaDR="0.000000"', $rep->xml);
        $this->assertStringContainsString('BaseDR="516.38"', $rep->xml);
        $this->assertStringContainsString('BaseDR="699.00"', $rep->xml);
        $this->assertStringContainsString('TotalTrasladosBaseIVA16="516.38"', $rep->xml);
        $this->assertStringContainsString('TotalTrasladosBaseIVA0="699.00"', $rep->xml);
        $this->assertDatabaseCount('cfdi_payment_document_taxes', 2);
    }

    public function test_autofactura_publica(): void
    {
        $this->post(route('autofactura.store'), [
            'folio_ticket' => 'INV-CFDI-1', 'total' => 1298,
            ...$this->receptor(),
        ])->assertOk();
        $this->assertDatabaseHas('cfdi_invoices', ['transaction_id' => $this->transaction->id]);
    }

    public function test_rep_requires_timbrada_cancelled_rep_frees_balance_and_live_rep_blocks_cancel(): void
    {
        $service = app(CfdiInvoiceService::class);
        $invoice = $service->createFromTransaction(
            $this->transaction, $this->receptor(), ['metodo_pago' => 'PPD']
        );

        // Sin timbrar no hay REP.
        try {
            $service->registerPayment($invoice, ['monto' => 1298, 'forma_pago' => '03']);
            $this->fail('REP sobre factura sin timbrar debió rechazarse');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('timbrada', $e->errors()['factura'][0]);
        }

        $invoice->forceFill(['status' => 'timbrada', 'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'])->save();
        $rep = $service->registerPayment($invoice->fresh(), ['monto' => 1298, 'forma_pago' => '03']);

        // Con REP vivo no se cancela la factura relacionada.
        try {
            $service->cancel($invoice->fresh(), '02');
            $this->fail('Cancelar con REP vivo debió rechazarse');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('REP', $e->errors()['factura'][0]);
        }
        // Saldo agotado: otro REP se pasa.
        try {
            $service->registerPayment($invoice->fresh(), ['monto' => 1, 'forma_pago' => '03']);
            $this->fail('REP por encima del saldo debió rechazarse');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('monto', $e->errors());
        }

        // Cancelar el REP (sin timbrar, anulación local) libera el saldo:
        // se puede registrar de nuevo por el total, parcialidad 1 otra vez.
        $service->cancel($rep, '02');
        $this->assertSame('cancelada', $rep->fresh()->status);
        $rep2 = $service->registerPayment($invoice->fresh(), ['monto' => 1298, 'forma_pago' => '03']);
        $this->assertStringContainsString('NumParcialidad="1"', $rep2->xml);
        $this->assertStringContainsString('ImpSaldoAnt="1298.00"', $rep2->xml);
    }

    public function test_global_preserva_objeto_imp_01_03_04_y_02(): void
    {
        $category = Category::firstOrFail();
        $warehouse = Warehouse::firstOrFail();
        $admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $ayer = now()->subDay();
        $casos = [
            // [objeto_imp, tax_rate, precio]
            ['01', 16, 1000],
            ['03', 16, 1160],
            ['04', 16, 500],
            ['02', 0, 699],
        ];
        foreach ($casos as $i => [$objeto, $rate, $price]) {
            $product = Product::create([
                'title' => "Prod {$objeto}", 'barcode' => "CFDI-G{$i}", 'sku' => "CFDI-G{$i}", 'image' => '',
                'description' => '', 'buy_price' => 100, 'sell_price' => $price, 'stock' => 5,
                'category_id' => $category->id, 'tax_rate' => $rate, 'sat_objeto_imp' => $objeto,
            ]);
            $ticket = Transaction::create([
                'cashier_id' => $admin->id, 'warehouse_id' => $warehouse->id,
                'invoice' => "INV-CFDI-G{$i}", 'cash' => $price, 'change' => 0, 'discount' => 0,
                'grand_total' => $price, 'payment_method' => 'cash', 'payment_status' => 'paid',
            ]);
            $ticket->details()->create([
                'product_id' => $product->id, 'qty' => 1, 'unit_price' => $price, 'price' => $price, 'discount_total' => 0,
            ]);
            DB::table('transactions')->where('id', $ticket->id)
                ->update(['created_at' => $ayer, 'updated_at' => $ayer, 'paid_at' => $ayer]);
        }

        $global = app(CfdiInvoiceService::class)->createGlobal($ayer->toDateString());
        // Nada se pierde: 1000 + 1160 + 500 + 699.
        $this->assertSame(3359.0, (float) $global->total);
        $this->assertSame(0.0, (float) $global->total_impuestos_trasladados);
        foreach (['01', '03', '04', '02'] as $objeto) {
            $this->assertStringContainsString("ObjetoImp=\"{$objeto}\"", $global->xml);
        }
        // Solo el concepto 02 (0%) desglosa traslado: concepto + nodo global.
        $this->assertSame(2, substr_count($global->xml, 'TasaOCuota="0.000000"'));
        $this->assertStringNotContainsString('TasaOCuota="0.160000"', $global->xml);
        $this->assertSame(
            ['01', '02', '03', '04'],
            $global->items()->pluck('objeto_imp')->sort()->values()->all()
        );
    }

    public function test_factura_con_envio_paqueteria_grava_16_aunque_mercancia_sea_0(): void
    {
        $category = Category::firstOrFail();
        $warehouse = Warehouse::firstOrFail();
        $admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $medicina = Product::create([
            'title' => 'Medicamento envío', 'barcode' => 'CFDI-E1', 'sku' => 'CFDI-E1', 'image' => '',
            'description' => '', 'buy_price' => 300, 'sell_price' => 500, 'stock' => 5,
            'category_id' => $category->id, 'tax_rate' => 0, 'sat_objeto_imp' => '02',
            'sat_clave_prod_serv' => '51101500', 'sat_clave_unidad' => 'H87',
        ]);
        $ticket = Transaction::create([
            'cashier_id' => $admin->id, 'warehouse_id' => $warehouse->id,
            'invoice' => 'INV-CFDI-E1', 'cash' => 616, 'change' => 0, 'discount' => 0,
            'grand_total' => 616, 'payment_method' => 'cash', 'payment_status' => 'paid',
            'shipping_cost' => 116, 'delivery_shipping_cost' => 116,
            'shipping_included_in_total' => true, 'delivery_type' => 'parcel',
        ]);
        $ticket->details()->create([
            'product_id' => $medicina->id, 'qty' => 1, 'unit_price' => 500, 'price' => 500, 'discount_total' => 0,
        ]);

        $invoice = app(CfdiInvoiceService::class)->createFromTransaction($ticket, $this->receptor());
        $this->assertSame(616.0, (float) $invoice->total);
        $this->assertSame(16.0, (float) $invoice->total_impuestos_trasladados);
        $envio = $invoice->items()->where('descripcion', 'Envío')->firstOrFail();
        $this->assertSame('78102200', $envio->clave_prod_serv);
        $this->assertSame(100.0, (float) $envio->importe);
        $this->assertSame(16.0, (float) $envio->tax_importe);
    }

    public function test_receptor_generico_exige_616_y_s01_y_regimen_corresponde_al_rfc(): void
    {
        $service = app(CfdiInvoiceService::class);
        foreach ([
            // RFC genérico con régimen/uso que no son 616/S01
            ['rfc' => 'XAXX010101000', 'nombre' => 'PUBLICO EN GENERAL', 'regimen' => '612', 'cp' => '64620', 'uso_cfdi' => 'G03'],
            // Persona moral (12) con régimen de física
            ['rfc' => 'CSU010101AAA', 'nombre' => 'CLINICA SUR', 'regimen' => '612', 'cp' => '64859', 'uso_cfdi' => 'G03'],
            // Persona moral con uso D (solo físicas)
            ['rfc' => 'CSU010101AAA', 'nombre' => 'CLINICA SUR', 'regimen' => '601', 'cp' => '64859', 'uso_cfdi' => 'D01'],
            // Régimen 616 sin S01
            ['rfc' => 'ABCD010101AAA', 'nombre' => 'JUAN PEREZ', 'regimen' => '616', 'cp' => '64620', 'uso_cfdi' => 'G03'],
        ] as $receptor) {
            try {
                $service->validateReceptor($receptor);
                $this->fail('Receptor inválido aceptado: '.json_encode($receptor));
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    public function test_emisor_mal_configurado_y_forma_pago_pue_99_se_rechazan(): void
    {
        config(['cfdi.emisor.rfc' => 'XAXX010101000']);
        try {
            app(CfdiInvoiceService::class)->createFromTransaction($this->transaction, $this->receptor());
            $this->fail('Emisor genérico aceptado');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('emisor', $e->errors());
        }
        config(['cfdi.emisor.rfc' => 'TMH010101AAA']);
        try {
            app(CfdiInvoiceService::class)->createFromTransaction(
                $this->transaction, $this->receptor(), ['metodo_pago' => 'PUE', 'forma_pago' => '99']
            );
            $this->fail('PUE con forma 99 aceptado');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('forma_pago', $e->errors());
        }
    }

    public function test_cancelar_pendiente_es_local_aunque_el_driver_sea_pac_real(): void
    {
        $service = app(CfdiInvoiceService::class);
        $invoice = $service->createFromTransaction($this->transaction, $this->receptor());
        config(['cfdi.pac.driver' => 'facturapi']);
        $cancelada = $service->cancel($invoice, '02');
        $this->assertSame('cancelada', $cancelada->status);
        // Motivo 01 sin UUID válido se rechaza antes de tocar el PAC.
        config(['cfdi.pac.driver' => 'simulado']);
        $otra = $service->createFromTransaction($this->transaction, $this->receptor());
        try {
            $service->cancel($otra, '01', 'no-es-uuid');
            $this->fail('Folio sustitución inválido aceptado');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('folio_sustitucion', $e->errors());
        }
    }

    public function test_global_mensual_agrupa_el_mes_y_bimestral_usa_meses_13_a_18(): void
    {
        $service = app(CfdiInvoiceService::class);
        // La remisión de setUp es de hoy: global mensual la incluye.
        $global = $service->createGlobal(now()->toDateString(), '04');
        $this->assertSame('04', $global->global_periodicidad);
        $this->assertSame(now()->format('m'), $global->global_meses);
        $this->assertStringContainsString('Venta remisión INV-CFDI-1', $global->xml);
        $service->cancel($global, '02');

        $bimestral = $service->createGlobal(now()->toDateString(), '05');
        $esperado = (string) (12 + intdiv((now()->month % 2 === 1 ? now()->month : now()->month - 1) + 1, 2));
        $this->assertSame($esperado, $bimestral->global_meses);
        $this->assertStringContainsString('Meses="'.$esperado.'"', $bimestral->xml);
    }

    public function test_autofactura_no_pisa_venta_a_publico_y_guarda_correo(): void
    {
        $ventaPublico = Customer::create([
            'name' => 'Venta a Público', 'rfc' => 'XAXX010101000',
            'razon_social' => 'PÚBLICO EN GENERAL', 'regimen_fiscal' => '616',
            'uso_cfdi' => 'S01', 'codigo_postal_fiscal' => '64620',
        ]);
        $this->transaction->update(['customer_id' => $ventaPublico->id]);

        $invoice = app(CfdiInvoiceService::class)->autofactura([
            'folio_ticket' => 'INV-CFDI-1', 'total' => 1298,
            'rfc' => 'CSU010101AAA', 'nombre' => 'CLINICA SUR', 'regimen' => '601',
            'cp' => '64859', 'uso_cfdi' => 'G03', 'email' => 'facturas@clinica.mx',
        ]);

        $this->assertSame('facturas@clinica.mx', $invoice->receptor_email);
        $this->assertSame('XAXX010101000', $ventaPublico->fresh()->rfc);
        $this->assertSame('Venta a Público', $ventaPublico->fresh()->name);
    }

    public function test_al_timbrar_se_envia_xml_y_pdf_al_correo_del_receptor(): void
    {
        Mail::fake();
        // PAC de prueba que sí timbra (el real es el único pendiente).
        $pac = new class extends PacManager
        {
            public function driver(): PacDriver
            {
                return new class implements PacDriver
                {
                    public function stamp($invoice, string $xml): array
                    {
                        return ['status' => 'timbrada', 'uuid' => '12345678-1234-1234-1234-1234567890ab',
                            'xml_timbrado' => $xml, 'response' => [], 'error' => null];
                    }

                    public function cancel($invoice, string $motivo, ?string $folioSustitucion): array
                    {
                        return ['status' => 'cancelada', 'response' => [], 'error' => null];
                    }
                };
            }

            public function driverName(): string
            {
                return 'facturapi';
            }
        };
        $this->app->instance(PacManager::class, $pac);
        // Producto con clave genérica bloquearía con PAC real: la
        // medicina de setUp no trae clave, se le pone una real.
        Product::query()->update(['sat_clave_prod_serv' => '51101500']);

        $invoice = app(CfdiInvoiceService::class)->createFromTransaction($this->transaction, [
            ...$this->receptor(), 'email' => 'cliente@example.com',
        ]);
        $this->assertSame('timbrada', $invoice->status);
        Mail::assertSent(CfdiTimbradaMail::class, fn ($mail) => $mail->hasTo('cliente@example.com')
            && count($mail->attachments()) === 2);
    }

    public function test_documento_de_venta_es_remision_no_factura(): void
    {
        $ticket = app(ThermalPrintService::class)->generateReceiptText($this->transaction);
        $this->assertStringContainsString('REMISIÓN', $ticket);
        $this->assertStringContainsString('Remisión: INV-CFDI-1', $ticket);
        $this->assertStringNotContainsString('Factura', $ticket);

        $es = json_decode(file_get_contents(resource_path('js/i18n/locales/es.json')), true);
        $this->assertSame('REMISIÓN', $es['receipt']['invoice']);
        $this->assertSame('Remisión', $es['common']['labels']['invoice']);
        // Factura solo queda para el CFDI.
        $this->assertSame('Facturación CFDI (SAT)', $es['products']['satTitle']);
    }
}
