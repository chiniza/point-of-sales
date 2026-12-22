<?php

namespace Tests\Feature\Customers;

use App\Models\Customer;
use Database\Seeders\VentaPublicoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerNullablePhoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_be_created_without_phone_or_address(): void
    {
        $customer = Customer::create(['name' => 'Cliente eventual']);

        $this->assertNull($customer->fresh()->no_telp);
        $this->assertNull($customer->fresh()->address);
    }

    public function test_venta_publico_seeder_runs_without_phone_or_address(): void
    {
        $this->seed(VentaPublicoSeeder::class);
        // Idempotente: segunda corrida no duplica ni truena.
        $this->seed(VentaPublicoSeeder::class);

        $this->assertSame(1, Customer::where('rfc', 'XAXX010101000')->count());
    }
}
