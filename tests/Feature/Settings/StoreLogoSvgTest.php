<?php

namespace Tests\Feature\Settings;

use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P0-6: el SVG del logo/icono se guarda en disco público; uno con script
 * u handlers es XSS almacenado y se rechaza. El SVG limpio pasa.
 */
class StoreLogoSvgTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $admin->markEmailAsVerified();
        $this->actingAs($admin);
        Storage::fake('public');
    }

    private function svgFile(string $contents, string $name = 'logo.svg'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'svg');
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, 'image/svg+xml', null, true);
    }

    private function postLogo(UploadedFile $file)
    {
        return $this->post(route('settings.store.update'), [
            'store_name' => 'Tienda Médica Health Care',
            'store_address' => 'Canadá 206',
            'store_logo' => $file,
        ]);
    }

    public function test_svg_with_script_is_rejected(): void
    {
        $this->postLogo($this->svgFile(
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="10" height="10"/></svg>'
        ))->assertSessionHasErrors('store_logo');
        $this->assertEmpty(Setting::get('store_logo'));
    }

    public function test_svg_with_event_handler_and_external_ref_is_rejected_even_renamed(): void
    {
        $this->postLogo($this->svgFile(
            '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><image href="https://evil.test/x.png"/></svg>',
            'logo.png'
        ))->assertSessionHasErrors('store_logo');
    }

    public function test_svg_with_doctype_entity_is_rejected(): void
    {
        $this->postLogo($this->svgFile(
            '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&xxe;</text></svg>'
        ))->assertSessionHasErrors('store_logo');
    }

    public function test_clean_svg_logo_is_accepted(): void
    {
        $this->postLogo($this->svgFile(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><defs><linearGradient id="g"><stop offset="0" stop-color="#0053E2"/></linearGradient></defs><rect width="10" height="10" fill="url(#g)"/></svg>'
        ))->assertSessionHasNoErrors();

        $logo = Setting::get('store_logo');
        $this->assertNotEmpty($logo);
        $this->assertStringEndsWith('.svg', $logo);
        Storage::disk('public')->assertExists($logo);
    }
}
