<?php

namespace Tests\Feature\Settings;

use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Quotation;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DocumentTicketService;
use App\Services\ThermalPrintService;
use App\Services\TicketFormatService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TicketFormatTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $vh;

    private Outlet $contry;

    private Warehouse $warehouse;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
        $this->actingAs($this->admin);

        $this->vh = Outlet::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'is_active' => true, 'is_sales_enabled' => true]);
        $this->contry = Outlet::create(['code' => 'CON', 'name' => 'Contry', 'is_active' => true, 'is_sales_enabled' => true]);
        $this->warehouse = Warehouse::create(['outlet_id' => $this->vh->id, 'code' => 'WH-VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true]);
        Setting::setForOutlet('store_name', 'Tienda Médica Health Care', $this->vh);
    }

    public function test_format_is_saved_per_branch_and_per_caja(): void
    {
        $formats = app(TicketFormatService::class);
        $formats->saveForOutlet($this->vh, null, ['paper_size' => '80mm', 'show_tax' => true]);
        $formats->saveForOutlet($this->vh, 'Caja 1', ['paper_size' => '58mm', 'show_tax' => false, 'header_text' => 'Hola']);
        $formats->saveForOutlet($this->contry, null, ['paper_size' => '58mm']);

        $this->assertSame('80mm', $formats->forOutlet($this->vh)['paper_size']);
        $caja = $formats->forOutlet($this->vh, 'Caja 1');
        $this->assertSame('58mm', $caja['paper_size']);
        $this->assertFalse($caja['show_tax']);
        $this->assertSame('Hola', $caja['header_text']);
        // Caja desconocida cae al predeterminado de su sucursal, no a otra.
        $this->assertSame('80mm', $formats->forOutlet($this->vh, 'Caja 9')['paper_size']);
        $this->assertSame('58mm', $formats->forOutlet($this->contry)['paper_size']);
        // Guardar el predeterminado sincroniza el setting legado.
        $this->assertSame('80mm', Setting::getForOutlet('printer_paper_size', $this->vh));
        $this->assertSame(32, $formats->charsPerLine($caja));
    }

    public function test_editor_save_only_ticket_format_and_printer_page_exposes_profiles(): void
    {
        $this->post(route('settings.printer.update'), [
            'outlet_id' => $this->vh->id,
            'caja' => 'Caja 2',
            'ticket_format' => [
                'paper_size' => '58mm',
                'chars_per_line' => 30,
                'show_customer' => false,
                'footer_text' => 'WhatsApp 81 1159 6528',
                'open_drawer' => 'never',
                'auto_cut' => false,
            ],
        ])->assertSessionHasNoErrors();

        $format = app(TicketFormatService::class)->forOutlet($this->vh, 'Caja 2');
        $this->assertSame('58mm', $format['paper_size']);
        $this->assertSame(30, $format['chars_per_line']);
        $this->assertFalse($format['show_customer']);
        $this->assertSame('never', $format['open_drawer']);

        $this->get(route('settings.printer', ['outlet_id' => $this->vh->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('selectedOutletId', $this->vh->id)
                ->where('ticketFormats.cajas.Caja 2.paper_size', '58mm')
                ->where('ticketStore.branch', 'Vista Hermosa'));
    }

    public function test_api_printer_returns_and_saves_ticket_format(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/api/v1/settings/printer', [
            'outlet_id' => $this->contry->id,
            'ticket_format' => ['paper_size' => '58mm', 'show_branch' => false],
        ])->assertOk()
            ->assertJsonPath('data.settings.ticket_format.paper_size', '58mm')
            ->assertJsonPath('data.settings.ticket_format.show_branch', false);

        $this->getJson('/api/v1/settings/printer?outlet_id='.$this->contry->id)
            ->assertOk()
            ->assertJsonPath('data.settings.outlet_id', $this->contry->id)
            ->assertJsonPath('data.settings.ticket_formats.default.paper_size', '58mm');
    }

    public function test_sale_receipt_text_applies_format_fields_and_width(): void
    {
        app(TicketFormatService::class)->saveForOutlet($this->vh, null, [
            'paper_size' => '58mm',
            'show_customer' => false,
            'show_tax' => false,
            'header_text' => 'Equipo médico',
            'footer_text' => 'Vuelve pronto',
        ]);

        $customer = Customer::create(['name' => 'María González', 'no_telp' => '8112345678']);
        $transaction = new Transaction([
            'invoice' => 'VH-1',
            'warehouse_id' => $this->warehouse->id,
            'customer_id' => $customer->id,
            'grand_total' => 1000,
            'tax_total' => 138,
            'payment_method' => 'cash',
            'cash' => 1000,
            'order_type' => 'in_store',
        ]);
        $transaction->setRelation('warehouse', $this->warehouse->load('outlet'));
        $transaction->setRelation('customer', $customer);
        $transaction->setRelation('details', collect());

        $text = app(ThermalPrintService::class)->generateReceiptText($transaction);

        $this->assertStringContainsString('Sucursal: Vista Hermosa', $text);
        $this->assertStringContainsString('Equipo médico', $text);
        $this->assertStringContainsString('Vuelve pronto', $text);
        $this->assertStringNotContainsString('María González', $text);
        $this->assertStringNotContainsString('IVA incluido', $text);
        foreach (explode("\n", $text) as $line) {
            $this->assertLessThanOrEqual(32, mb_strlen($line), $line);
        }
    }

    public function test_quotation_and_return_tickets_use_branch_format(): void
    {
        app(TicketFormatService::class)->saveForOutlet($this->vh, null, [
            'paper_size' => '58mm',
            'show_seller' => false,
        ]);
        $customer = Customer::create(['name' => 'Cliente Cotización', 'no_telp' => '8112345678']);
        $quotation = Quotation::create([
            'folio' => 'COT-1', 'customer_id' => $customer->id,
            'warehouse_id' => $this->warehouse->id, 'created_by' => $this->admin->id,
            'status' => 'borrador', 'subtotal' => 862, 'tax_total' => 138,
            'discount' => 0, 'total' => 1000,
        ]);
        $quotation->items()->create(['description' => 'Silla de ruedas', 'qty' => 1, 'unit_price' => 1000, 'tax_rate' => 16, 'line_total' => 1000]);

        $ticket = app(DocumentTicketService::class)->quotation($quotation);
        $this->assertStringContainsString('COTIZACIÓN', $ticket['text']);
        $this->assertStringContainsString('Cliente Cotización', $ticket['text']);
        $this->assertStringNotContainsString('Atendió:', $ticket['text']);
        foreach (explode("\n", $ticket['text']) as $line) {
            $this->assertLessThanOrEqual(32, mb_strlen($line), $line);
        }

        $this->get(route('quotations.ticket', $quotation))
            ->assertOk()
            ->assertSee('Imprimir en térmica')
            ->assertSee('58mm', false);

        $sale = Transaction::create([
            'cashier_id' => $this->admin->id, 'customer_id' => $customer->id,
            'warehouse_id' => $this->warehouse->id, 'invoice' => 'VH-ORIGINAL',
            'cash' => 1000, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0,
            'grand_total' => 1000, 'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        $salesReturn = SalesReturn::create([
            'code' => 'DEV-1', 'transaction_id' => $sale->id, 'warehouse_id' => $this->warehouse->id,
            'customer_id' => $customer->id, 'cashier_id' => $this->admin->id,
            'status' => 'completed', 'return_type' => 'refund_cash',
            'refund_amount' => 1000, 'credited_amount' => 0, 'total_return_amount' => 1000,
        ]);
        $returnTicket = app(DocumentTicketService::class)->salesReturn($salesReturn);
        $this->assertStringContainsString('DEVOLUCIÓN', $returnTicket['text']);
        $this->assertStringContainsString('Total devolución', $returnTicket['text']);
    }
}
