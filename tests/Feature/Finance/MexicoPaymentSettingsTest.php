<?php

namespace Tests\Feature\Finance;

use App\Models\PaymentSetting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MexicoPaymentSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
        Sanctum::actingAs($this->admin, ['*']);
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();
    }

    public function test_api_saves_mexico_methods_and_encrypts_access_token(): void
    {
        $this->putJson('/api/v1/settings/payments', [
            'default_gateway' => 'mercado_pago',
            'cash_enabled' => true,
            'card_enabled' => true,
            'card_terminal_provider' => 'Clip',
            'card_terminal_id' => 'TERM-1',
            'card_commission_rate' => 3.5,
            'bank_transfer_enabled' => true,
            'bank_transfer_bank' => 'BBVA',
            'bank_transfer_clabe' => '012345678901234567',
            'bank_transfer_holder' => 'Tienda Médica Health Care',
            'mercado_pago_enabled' => true,
            'mercado_pago_public_key' => 'APP_USR-public',
            'mercado_pago_access_token' => 'APP_USR-secret-token',
            'mercado_pago_mode' => 'production',
        ])->assertOk()
            ->assertJsonPath('data.setting.card_terminal_provider', 'Clip')
            ->assertJsonPath('data.setting.mercado_pago_mode', 'production')
            ->assertJsonPath('data.setting.mercado_pago_access_token_configured', true)
            ->assertDontSee('APP_USR-secret-token', false);

        $setting = PaymentSetting::firstOrFail();
        $this->assertSame('APP_USR-secret-token', $setting->mercado_pago_access_token);
        $raw = DB::table('payment_settings')->where('id', $setting->id)->value('mercado_pago_access_token');
        $this->assertNotSame('APP_USR-secret-token', $raw);
        $this->assertContains('bank_transfer', array_column($setting->enabledGateways(), 'value'));

        // Token en blanco conserva el guardado; método apagado sale de caja.
        $this->putJson('/api/v1/settings/payments', [
            'default_gateway' => 'cash',
            'card_enabled' => false,
            'mercado_pago_access_token' => '',
        ])->assertOk();
        $setting->refresh();
        $this->assertSame('APP_USR-secret-token', $setting->mercado_pago_access_token);
        $this->assertNotContains('card', array_column($setting->enabledGateways(), 'value'));
    }

    public function test_default_must_be_enabled_and_clabe_validated(): void
    {
        $this->putJson('/api/v1/settings/payments', [
            'default_gateway' => 'card',
            'card_enabled' => false,
            'bank_transfer_clabe' => '123',
        ])->assertStatus(422)->assertJsonValidationErrors(['default_gateway', 'bank_transfer_clabe']);
    }
}
