<?php

namespace Tests\Feature\Settings;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Quotation;
use App\Models\Receivable;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CrmAutomationService;
use App\Services\WhatsAppNotificationService;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WhatsappPerOutletTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $vistaHermosa;

    private Outlet $contry;

    private Warehouse $warehouseVH;

    private Warehouse $warehouseContry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vistaHermosa = Outlet::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'is_active' => true, 'is_sales_enabled' => true]);
        $this->contry = Outlet::create(['code' => 'CON', 'name' => 'Contry', 'is_active' => true, 'is_sales_enabled' => true]);
        $this->warehouseVH = Warehouse::create(['outlet_id' => $this->vistaHermosa->id, 'code' => 'WH-VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true]);
        $this->warehouseContry = Warehouse::create(['outlet_id' => $this->contry->id, 'code' => 'WH-CON', 'name' => 'Contry', 'type' => 'branch', 'is_active' => true]);
    }

    private function enableWhatsapp(Outlet $outlet, array $extra = []): void
    {
        Setting::setForOutlet('wa_service_url', 'http://wa.test', $outlet);
        Setting::setForOutlet('wa_enabled', '1', $outlet);
        foreach ($extra as $key => $value) {
            Setting::setForOutlet($key, $value, $outlet);
        }
    }

    private function customer(string $phone = '81 1234 5678'): Customer
    {
        return Customer::create([
            'name' => 'Cliente Prueba',
            'no_telp' => $phone,
            'address' => 'Monterrey',
            'loyalty_total_spent' => 0,
            'loyalty_transaction_count' => 0,
        ]);
    }

    public function test_migration_copies_global_account_to_primary_branch_and_is_idempotent(): void
    {
        Setting::set('wa_service_url', 'http://wa.test');
        Setting::set('wa_enabled', '1');
        Setting::set('wa_auto_invoice', '1');
        Setting::set('wa_phone', '528111111111');

        $migration = require database_path('migrations/2026_12_22_000100_whatsapp_por_sucursal.php');
        $migration->up();
        $migration->up(); // idempotente: segunda corrida no duplica ni pisa

        // Sucursal principal con la cuenta migrada y la sesión histórica.
        $this->assertSame('1', Setting::getForOutletOnly('wa_enabled', $this->vistaHermosa));
        $this->assertSame('default', Setting::getForOutletOnly('wa_session_id', $this->vistaHermosa));
        $this->assertSame('528111111111', Setting::getForOutletOnly('wa_phone', $this->vistaHermosa));
        $this->assertSame(1, DB::table('settings')->where('key', 'wa_enabled')->where('outlet_id', $this->vistaHermosa->id)->count());

        // La global queda como respaldo y Contry queda sin configurar.
        $this->assertSame('1', Setting::get('wa_enabled'));
        $this->assertNull(Setting::getForOutletOnly('wa_enabled', $this->contry));

        $service = app(WhatsAppService::class);
        $this->assertSame('default', $service->sessionIdFor($this->vistaHermosa));
        $this->assertSame('outlet-'.$this->contry->id, $service->sessionIdFor($this->contry));
        $this->assertTrue($service->isAvailable($this->vistaHermosa));
        $this->assertFalse($service->isAvailable($this->contry));
    }

    public function test_unconfigured_branch_does_not_inherit_global_or_other_branch_account(): void
    {
        Setting::set('wa_service_url', 'http://wa.test');
        Setting::set('wa_enabled', '1');
        $this->enableWhatsapp($this->vistaHermosa);

        $service = app(WhatsAppService::class);

        $this->assertTrue($service->isAvailable($this->vistaHermosa));
        $this->assertFalse($service->isAvailable($this->contry));
        $this->assertFalse($service->accountFor($this->contry)['configured']);
    }

    public function test_send_uses_each_branch_session(): void
    {
        $this->enableWhatsapp($this->vistaHermosa);
        $this->enableWhatsapp($this->contry);
        Setting::set('wa_service_url', 'http://wa.test');
        Http::fake(['http://wa.test/*' => Http::response(['status' => true])]);

        $service = app(WhatsAppService::class);
        $this->assertTrue($service->send('8112345678', 'hola VH', $this->vistaHermosa));
        $this->assertTrue($service->send('8112345678', 'hola Contry', $this->contry));
        $this->assertTrue($service->send('8112345678', 'hola global'));

        $sessions = [];
        Http::assertSent(function ($request) use (&$sessions) {
            $sessions[] = $request['session'];

            return true;
        });
        $this->assertSame(
            ['outlet-'.$this->vistaHermosa->id, 'outlet-'.$this->contry->id, 'default'],
            $sessions
        );
    }

    public function test_phone_normalization_mexico(): void
    {
        $this->assertSame('528112345678', WhatsAppService::normalizePhone('81 1234 5678'));
        $this->assertSame('528112345678', WhatsAppService::normalizePhone('+52 81 1234 5678'));
        $this->assertSame('528112345678', WhatsAppService::normalizePhone('5218112345678'));
        $this->assertNull(WhatsAppService::normalizePhone('123'));
        $this->assertNull(WhatsAppService::normalizePhone(null));
    }

    public function test_settings_page_and_update_are_per_branch(): void
    {
        foreach (['whatsapp-settings-access', 'whatsapp-settings-update'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $user = User::factory()->create();
        $user->givePermissionTo(['whatsapp-settings-access', 'whatsapp-settings-update']);
        $user->outlets()->attach([
            $this->vistaHermosa->id => ['is_default' => true],
            $this->contry->id => ['is_default' => false],
        ]);
        Setting::set('wa_service_url', 'http://wa.test');
        Http::fake(['http://wa.test/*' => Http::response(['connected' => false, 'phone' => null, 'qr' => null, 'starting' => false])]);

        $this->actingAs($user)
            ->get(route('settings.whatsapp', ['outlet_id' => $this->contry->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedOutletId', $this->contry->id)
                ->where('settings.wa_session_id', 'outlet-'.$this->contry->id)
                ->where('settings.wa_configured', false)
                ->has('outlets', 2));

        $this->actingAs($user)
            ->post(route('settings.whatsapp.update'), [
                'outlet_id' => $this->contry->id,
                'wa_service_url' => '',
                'wa_phone' => '81 9999 8888',
                'wa_enabled' => true,
                'wa_auto_invoice' => true,
                'wa_auto_quotation' => false,
                'wa_auto_reminder' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('528199998888', Setting::getForOutletOnly('wa_phone', $this->contry));
        $this->assertTrue(Setting::getBoolForOutletOnly('wa_enabled', $this->contry));
        // Vista Hermosa no se tocó.
        $this->assertNull(Setting::getForOutletOnly('wa_enabled', $this->vistaHermosa));

        // Sucursal sin acceso: 403.
        $other = Outlet::create(['code' => 'OTR', 'name' => 'Otra', 'is_active' => true]);
        $this->actingAs($user)
            ->post(route('settings.whatsapp.update'), [
                'outlet_id' => $other->id,
                'wa_enabled' => true,
            ])
            ->assertForbidden();
    }

    public function test_ticket_queues_from_sale_branch_and_blocks_unconfigured_branch(): void
    {
        Queue::fake();
        $customer = $this->customer();
        $user = User::factory()->create();
        $this->enableWhatsapp($this->contry);

        $saleContry = Transaction::create([
            'cashier_id' => $user->id,
            'warehouse_id' => $this->warehouseContry->id,
            'customer_id' => $customer->id,
            'invoice' => 'TRX-CON-001',
            'cash' => 1000,
            'change' => 0,
            'discount' => 0,
            'grand_total' => 1000,
            'payment_status' => 'pending',
        ]);
        $saleVH = Transaction::create([
            'cashier_id' => $user->id,
            'warehouse_id' => $this->warehouseVH->id,
            'customer_id' => $customer->id,
            'invoice' => 'TRX-VH-001',
            'cash' => 1000,
            'change' => 0,
            'discount' => 0,
            'grand_total' => 1000,
            'payment_status' => 'pending',
        ]);

        $notifications = app(WhatsAppNotificationService::class);

        $result = $notifications->queueTicket($saleContry, manual: true);
        $this->assertTrue($result['queued']);
        $this->assertSame($this->contry->id, $result['outlet']->id);
        Queue::assertPushed(SendWhatsAppMessage::class, fn (SendWhatsAppMessage $job) => $job->outletId === $this->contry->id
            && $job->target === '528112345678'
            && str_contains($job->message, 'Contry'));

        // Vista Hermosa sin WhatsApp: no sale de Contry ni de la global.
        $blocked = $notifications->queueTicket($saleVH, manual: true);
        $this->assertFalse($blocked['queued']);
        $this->assertStringContainsString('Vista Hermosa', $blocked['reason']);
        Queue::assertPushed(SendWhatsAppMessage::class, 1);
    }

    public function test_quotation_and_receivable_queue_from_their_branch(): void
    {
        Queue::fake();
        $customer = $this->customer();
        $user = User::factory()->create();
        $this->enableWhatsapp($this->vistaHermosa);

        $quotation = Quotation::create([
            'folio' => 'COT-TEST-001',
            'customer_id' => $customer->id,
            'warehouse_id' => $this->warehouseVH->id,
            'created_by' => $user->id,
            'status' => 'borrador',
            'valid_until' => now()->addDays(15),
            'subtotal' => 862,
            'tax_total' => 138,
            'discount' => 0,
            'total' => 1000,
        ]);
        $quotation->items()->create([
            'description' => 'Silla de ruedas',
            'qty' => 1,
            'unit_price' => 1000,
            'tax_rate' => 16,
            'line_total' => 1000,
        ]);

        $result = app(WhatsAppNotificationService::class)->queueQuotation($quotation, manual: true);
        $this->assertTrue($result['queued']);
        $this->assertSame('enviada', $quotation->fresh()->status);
        Queue::assertPushed(SendWhatsAppMessage::class, fn (SendWhatsAppMessage $job) => $job->outletId === $this->vistaHermosa->id
            && str_contains($job->message, 'COT-TEST-001')
            && str_contains($job->message, 'Vista Hermosa'));

        $sale = Transaction::create([
            'cashier_id' => $user->id,
            'warehouse_id' => $this->warehouseVH->id,
            'customer_id' => $customer->id,
            'invoice' => 'TRX-VH-002',
            'cash' => 0,
            'change' => 0,
            'discount' => 0,
            'grand_total' => 1000,
            'payment_status' => 'pending',
        ]);
        $receivable = Receivable::create([
            'customer_id' => $customer->id,
            'transaction_id' => $sale->id,
            'invoice' => 'RCV-VH-001',
            'total' => 1000,
            'paid' => 0,
            'due_date' => now()->addDays(3),
            'status' => 'unpaid',
        ]);

        $result = app(WhatsAppNotificationService::class)->queueReceivableReminder($receivable, manual: true);
        $this->assertTrue($result['queued']);
        Queue::assertPushed(SendWhatsAppMessage::class, 2);
    }

    public function test_job_sends_with_branch_session_and_skips_disabled_branch(): void
    {
        $this->enableWhatsapp($this->contry);
        Http::fake(['http://wa.test/*' => Http::response(['status' => true])]);

        $job = new SendWhatsAppMessage('8112345678', 'hola', $this->contry->id);
        $job->handle(app(WhatsAppService::class), app(CrmAutomationService::class));

        Http::assertSent(fn ($request) => $request['session'] === 'outlet-'.$this->contry->id);

        // Sucursal apagada: no envía ni truena (sin reintentos).
        Http::fake(['http://wa.test/*' => Http::response(['status' => true])]);
        $job = new SendWhatsAppMessage('8112345678', 'hola', $this->vistaHermosa->id);
        $job->handle(app(WhatsAppService::class), app(CrmAutomationService::class));
        Http::assertNothingSent();
    }

    private function configureGateway(string $token = 'secreto-prueba'): void
    {
        Setting::set('wa_service_url', 'http://wa.test');
        config(['services.whatsapp.service_token' => $token]);
    }

    public function test_status_and_start_explain_token_mismatch_on_401(): void
    {
        $this->configureGateway();
        Http::fake(['http://wa.test/*' => Http::response(['status' => false, 'code' => 'unauthorized'], 401)]);

        $service = app(WhatsAppService::class);
        $status = $service->status($this->contry);
        $this->assertFalse($status['connected']);
        $this->assertSame('unauthorized', $status['error_code']);
        $this->assertStringContainsString('WA_SERVICE_TOKEN', $status['error']);
        $this->assertStringContainsString('no coincide', $status['error']);

        $start = $service->start($this->contry);
        $this->assertFalse($start['status']);
        $this->assertSame('unauthorized', $start['error_code']);
        $this->assertStringContainsString('no coincide', $start['error']);
    }

    public function test_status_explains_gateway_without_token_on_503(): void
    {
        $this->configureGateway();
        Http::fake(['http://wa.test/*' => Http::response(['status' => false, 'code' => 'token_not_configured'], 503)]);

        $status = app(WhatsAppService::class)->status($this->contry);
        $this->assertSame('token_not_configured', $status['error_code']);
        $this->assertStringContainsString('no tiene configurado WA_SERVICE_TOKEN', $status['error']);
    }

    public function test_status_explains_unavailable_gateway_on_generic_503(): void
    {
        $this->configureGateway();
        Http::fake(['http://wa.test/*' => Http::response('Service Unavailable', 503)]);

        $status = app(WhatsAppService::class)->status($this->contry);
        $this->assertSame('service_unavailable', $status['error_code']);
        $this->assertStringContainsString('contenedor whatsapp', $status['error']);
    }

    public function test_status_and_start_explain_unreachable_gateway(): void
    {
        $this->configureGateway();
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));

        $service = app(WhatsAppService::class);
        $status = $service->status($this->contry);
        $this->assertSame('unreachable', $status['error_code']);
        $this->assertStringContainsString('No se pudo contactar el servicio de WhatsApp', $status['error']);

        $start = $service->start($this->contry);
        $this->assertFalse($start['status']);
        $this->assertSame('unreachable', $start['error_code']);
    }

    public function test_status_explains_missing_local_token_without_calling_gateway(): void
    {
        $this->configureGateway('');
        Http::fake();

        $status = app(WhatsAppService::class)->status($this->contry);
        $this->assertSame('token_missing', $status['error_code']);
        $this->assertStringContainsString('Falta WA_SERVICE_TOKEN en la app', $status['error']);
        Http::assertNothingSent();
    }

    public function test_status_passes_through_session_error_from_gateway(): void
    {
        $this->configureGateway();
        Http::fake(['http://wa.test/*' => Http::response([
            'session' => 'outlet-'.$this->contry->id,
            'connected' => false,
            'phone' => null,
            'qr' => null,
            'starting' => false,
            'linked' => true,
            'error' => 'Falló la autenticación de WhatsApp de esta sucursal: hay que volver a escanear el QR.',
        ])]);

        $status = app(WhatsAppService::class)->status($this->contry);
        $this->assertFalse($status['connected']);
        $this->assertStringContainsString('volver a escanear el QR', $status['error']);
    }
}
