<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\PlatformAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Shell da gestão: mesmo layout do /admin com marca "Gestão", destaque próprio, usuário/papel na topbar e "Sair" por POST.
 */
class PlatformShellTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_dashboard_renders_the_shared_shell_with_platform_branding(): void
    {
        $admin = PlatformAdmin::factory()->finance()->create(['name' => 'Ana <b>Lima</b>']);

        $html = $this->actingAs($admin, 'platform')->get(route('platform.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('data-area="platform"', $html);
        $this->assertStringContainsString('class="adm-shell"', $html);
        $this->assertStringContainsString('<h1 class="adm-page-header__title">Painel</h1>', $html);
        $this->assertStringContainsString('<title>Painel | Gestão</title>', $html);
        $this->assertStringContainsString('Financeiro</span>', $html);
        $this->assertStringContainsString('Ana', $html);
        $this->assertStringNotContainsString('<b>Lima</b>', $html);
        $this->assertStringContainsString('action="'.route('platform.logout').'"', $html);
        $this->assertStringContainsString('href="'.route('platform.dashboard').'"', $html);
        $this->assertStringNotContainsString('/admin/sortition/create', $html);
        $this->assertStringNotContainsString('/admin/logout', $html);
    }

    public function test_admin_panel_keeps_its_own_branding_and_menu(): void
    {
        $html = $this->actingAs(Customer::factory()->create(['name' => 'Maria Souza']), 'admin')
            ->get('/admin')->assertOk()->getContent();

        $this->assertStringContainsString('<body class="adm-body">', $html);
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
        $this->assertStringContainsString('href="'.url('/admin/sortition/create').'"', $html);
        $this->assertStringContainsString('href="'.url('/admin/logout').'"', $html);
        $this->assertStringContainsString('<span class="adm-user__name">Maria Souza</span>', $html);
        $this->assertStringNotContainsString('data-area="platform"', $html);
    }
}
