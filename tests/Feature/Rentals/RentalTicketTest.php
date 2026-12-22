<?php

namespace Tests\Feature\Rentals;

use App\Models\Category;
use App\Models\Customer;
use App\Models\DocumentFolioAllocation;
use App\Models\Product;
use App\Models\Rental;
use App\Models\RentalUnit;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RentalTicketTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $vh;

    private Customer $customer;

    private RentalUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->first();
        $admin->markEmailAsVerified();
        $this->actingAs($admin);

        $this->vh = Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
        $category = Category::create(['name' => 'Rentas', 'description' => 'x']);
        $product = Product::create(['title' => 'Silla de ruedas', 'category_id' => $category->id, 'buy_price' => 1000, 'sell_price' => 2000, 'stock' => 0, 'tax_rate' => 0, 'sku' => 'SR-1', 'barcode' => 'SR-1']);
        $this->customer = Customer::create(['name' => 'Cliente Renta', 'no_telp' => '8112345678', 'rfc' => 'XAXX010101001']);
        $this->unit = RentalUnit::create([
            'product_id' => $product->id, 'warehouse_id' => $this->vh->id, 'serial_number' => 'SERIE-001',
            'daily_rate' => 100, 'weekly_rate' => 500, 'monthly_rate' => 1500,
            'deposit_amount' => 1000, 'late_fee_per_day' => 150,
        ]);
    }

    private function createRental(): Rental
    {
        $this->post(route('rentals.store'), [
            'rental_unit_id' => $this->unit->id,
            'customer_id' => $this->customer->id,
            'starts_at' => now()->subDays(5)->toDateTimeString(),
            'due_at' => now()->subDays(2)->toDateTimeString(),
            'rate_type' => 'dia',
        ])->assertSessionHasNoErrors();

        return Rental::firstOrFail();
    }

    public function test_ticket_on_create_and_reprint(): void
    {
        $rental = $this->createRental();
        // 3 días x $100 = $300 renta + $1,000 depósito = $1,300.
        $this->assertSame('REN-000001', $rental->folio);

        $this->get(route('rentals.ticket', $rental))
            ->assertOk()
            ->assertSee('TICKET DE RENTA')
            ->assertSee('REN-000001')
            ->assertSee('Cliente Renta')
            ->assertSee('Silla de ruedas')
            ->assertSee('SERIE-001')
            ->assertSee('Vista Hermosa')
            ->assertSee('$300.00')
            ->assertSee('$1,000.00')
            ->assertSee('$1,300.00');

        // Reimprimir no asigna otro folio.
        $this->get(route('rentals.ticket', $rental).'?print=1')->assertOk();
        $this->assertSame(1, DocumentFolioAllocation::where('document_type', 'renta')->count());
    }

    public function test_ticket_on_return_shows_late_damage_and_deposit(): void
    {
        $rental = $this->createRental();

        $this->post(route('rentals.return', $rental), [
            'warehouse_return_id' => $this->vh->id,
            'damage_charge' => 200,
            'return_condition' => 'Llanta ponchada',
        ])->assertSessionHasNoErrors();

        // 2 días de mora x $150 = $300 + $200 daño; regresa $500.
        $this->get(route('rentals.ticket', $rental))
            ->assertOk()
            ->assertSee('DEVOLUCIÓN DE RENTA')
            ->assertSee('Mora (2 día(s))')
            ->assertSee('$300.00')
            ->assertSee('$200.00')
            ->assertSee('Depósito a regresar')
            ->assertSee('$500.00')
            ->assertSee('Llanta ponchada');
    }

    public function test_api_ticket_text_and_network_without_printer(): void
    {
        $rental = $this->createRental();
        Sanctum::actingAs(User::where('email', 'arya@gmail.com')->first(), ['*']);

        $response = $this->getJson("/api/v1/rentals/{$rental->id}/ticket")
            ->assertOk()
            ->assertJsonPath('data.folio', 'REN-000001')
            ->assertJsonPath('data.serial_number', 'SERIE-001')
            ->assertJsonPath('data.branch', 'Vista Hermosa')
            ->assertJsonPath('data.total', 1300);
        $this->assertStringContainsString('REN-000001', $response->json('data.text'));
        $this->assertStringContainsString('TOTAL A COBRAR', $response->json('data.text'));

        // Sin impresora de red configurada: 502 con mensaje, no 500.
        $this->postJson("/api/v1/rentals/{$rental->id}/ticket/network")->assertStatus(502);
        $this->post(route('rentals.ticket.network', $rental))->assertStatus(502);
    }
}
