<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Sin landing pública (raíz -> login/dashboard): el POS es privado,
// robots bloquea todo y las rutas públicas legacy dan 404.
class PublicSeoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('app_setup_completed', true);
    }

    public function test_root_redirects_to_login_without_session(): void
    {
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_legacy_public_pages_are_gone(): void
    {
        $this->get('/fitur')->assertNotFound();
        $this->get('/roadmap')->assertNotFound();
    }

    public function test_login_is_noindex(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_robots_disallows_everything(): void
    {
        $robots = file_get_contents(public_path('robots.txt'));

        $this->assertStringContainsString("User-agent: *\nDisallow: /", $robots);
    }
}
