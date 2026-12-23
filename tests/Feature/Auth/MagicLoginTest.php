<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MagicLoginTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $target;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::set('app_setup_completed', true);
        config(['features.magic_login' => true]);

        $this->admin = User::factory()->create();
        $this->admin->markEmailAsVerified();
        $this->admin->assignRole(Role::findOrCreate('super-admin', 'web'));

        $this->target = User::factory()->create();
        $this->target->markEmailAsVerified();
    }

    private function generateUrl(): string
    {
        $response = $this->actingAs($this->admin)
            ->from(route('users.index'))
            ->post(route('users.magic-link', $this->target));

        $response->assertRedirect(route('users.index'));
        $response->assertSessionHas('magicLoginUrl');

        return session('magicLoginUrl');
    }

    public function test_flag_off_returns_404_for_generate_and_consume(): void
    {
        config(['features.magic_login' => false]);

        $this->actingAs($this->admin)
            ->post(route('users.magic-link', $this->target))
            ->assertNotFound();

        $this->get('/magic-login/'.str_repeat('a', 64))->assertNotFound();
    }

    public function test_non_super_admin_cannot_generate(): void
    {
        $manager = User::factory()->create();
        $manager->markEmailAsVerified();
        $manager->assignRole(Role::findOrCreate('manager', 'web'));

        $this->actingAs($manager)
            ->post(route('users.magic-link', $this->target))
            ->assertForbidden();
    }

    public function test_valid_link_logs_in_once_and_second_use_fails(): void
    {
        $url = $this->generateUrl();

        $this->post('/logout');
        $this->assertGuest();

        $this->get($url)->assertRedirect(route('dashboard.access'));
        $this->assertAuthenticatedAs($this->target);

        $this->post('/logout');
        $this->assertGuest();

        $this->get($url)->assertNotFound();
        $this->assertGuest();
    }

    public function test_expired_link_fails(): void
    {
        $url = $this->generateUrl();
        $token = basename(parse_url($url, PHP_URL_PATH));

        // Simula expiración: el hash ya no vive en Cache.
        Cache::forget('magic-login:'.hash('sha256', $token));

        $this->post('/logout');
        $this->get($url)->assertNotFound();
        $this->assertGuest();
    }

    public function test_token_is_stored_only_as_hash_and_audited_without_token(): void
    {
        $url = $this->generateUrl();
        $token = basename(parse_url($url, PHP_URL_PATH));

        $this->assertSame(64, strlen($token));
        $this->assertNull(Cache::get('magic-login:'.$token));
        $this->assertNotNull(Cache::get('magic-login:'.hash('sha256', $token)));

        $log = AuditLog::where('event', 'magic_login.generated')->latest()->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString($token, json_encode($log->toArray()));
    }
}
