<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\PlatformAdmin;
use App\Support\PlatformArea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Gestão invisível: 404 para quem não é da equipe, guards isolados, noindex em toda resposta, lista de IPs
 * e o prefixo secreto fora de robots.txt, do build público e das páginas do site e do /admin.
 */
class PlatformAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_guest_gets_plain_404_instead_of_a_redirect(): void
    {
        $response = $this->get(route('platform.dashboard'))->assertNotFound();
        $this->post(route('platform.logout'))->assertNotFound();

        $this->assertFalse($response->headers->has('X-Robots-Tag'), 'O 404 da gestão precisa ser igual ao 404 do site.');
        $this->assertStringNotContainsString((string) PlatformArea::path(), (string) $response->getContent());
    }

    public function test_raffle_owner_signed_in_on_admin_gets_404(): void
    {
        $this->actingAs(Customer::factory()->create(), 'admin')
            ->get(route('platform.dashboard'))
            ->assertNotFound();
    }

    public function test_platform_admin_is_not_signed_in_on_admin_panel(): void
    {
        $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
            ->get('/admin')
            ->assertRedirect('/admin/login');
    }

    public function test_disabled_admin_with_open_session_is_signed_out_with_404(): void
    {
        $admin = PlatformAdmin::factory()->create();
        $this->actingAs($admin, 'platform');
        $admin->update(['disabled_at' => now()]);

        $this->get(route('platform.dashboard'))->assertNotFound();
        $this->assertGuest('platform');
    }

    public function test_login_and_internal_pages_are_not_indexable(): void
    {
        $login = $this->get(route('platform.login'))->assertOk();
        $dashboard = $this->actingAs(PlatformAdmin::factory()->create(), 'platform')->get(route('platform.dashboard'))->assertOk();

        foreach ([$login, $dashboard] as $response) {
            $response->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
            $response->assertHeader('Referrer-Policy', 'no-referrer');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow, noarchive">', (string) $response->getContent());
        }
    }

    public function test_ip_outside_allowed_list_gets_404_even_on_login(): void
    {
        config(['rifa.platform_allowed_ips' => '198.51.100.10, 10.0.0.0/8']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
        $this->get(route('platform.login'))->assertNotFound();
        $this->actingAs(PlatformAdmin::factory()->create(), 'platform')->get(route('platform.dashboard'))->assertNotFound();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])->get(route('platform.dashboard'))->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])->get(route('platform.dashboard'))->assertOk();
    }

    public function test_secret_path_is_not_published_in_robots_or_public_build(): void
    {
        $path = (string) PlatformArea::path();

        $this->assertStringNotContainsString($path, File::get(public_path('robots.txt')));
        $this->assertStringNotContainsString(PlatformArea::LOCAL_DEFAULT_PATH, File::get(public_path('robots.txt')));

        $buildDir = public_path('build');
        $files = is_dir($buildDir) ? File::allFiles($buildDir) : [];
        foreach ($files as $file) {
            $this->assertStringNotContainsString($path, $file->getContents(), $file->getRelativePathname());
            $this->assertStringNotContainsString('/'.PlatformArea::LOCAL_DEFAULT_PATH, $file->getContents(), $file->getRelativePathname());
        }
    }

    public function test_site_and_admin_pages_do_not_link_to_the_platform(): void
    {
        $path = (string) PlatformArea::path();

        $this->assertStringNotContainsString($path, (string) $this->get('/')->getContent());
        $this->assertStringNotContainsString($path, (string) $this->get('/admin/login')->getContent());
        $this->assertStringNotContainsString($path, (string) $this->actingAs(Customer::factory()->create(), 'admin')->get('/admin')->getContent());
    }
}
