<?php

namespace Tests\Feature\Platform;

use App\Http\Middleware\EnsurePlatformAdminIsActive;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Minha conta e sessão da gestão: trocar senha, sair dos outros dispositivos (as outras sessões caem com 404)
 * e expiração por inatividade (rifa.platform_idle_minutes, padrão 30 min) com volta ao login.
 */
class PlatformAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_every_role_opens_own_account_and_guest_gets_404(): void
    {
        $this->get(route('platform.account.index'))->assertNotFound();

        foreach ([PlatformAdmin::factory()->create(), PlatformAdmin::factory()->finance()->create(), PlatformAdmin::factory()->support()->create()] as $admin) {
            $this->actingAs($admin, 'platform')->get(route('platform.account.index'))
                ->assertOk()
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
                ->assertSee('Trocar senha')
                ->assertSee('Sair de todos os outros dispositivos')
                ->assertSee($admin->email);
        }
    }

    public function test_change_password_requires_current_password_and_strong_new_one(): void
    {
        $admin = PlatformAdmin::factory()->create(['password' => 'senha-antiga-123']);
        $this->actingAs($admin, 'platform');

        $this->post(route('platform.account.password'), ['current_password' => 'errada', 'password' => 'senha-nova-456', 'password_confirmation' => 'senha-nova-456'])
            ->assertSessionHas('toast', ['danger', 'Senha atual incorreta.']);
        $this->post(route('platform.account.password'), ['current_password' => 'senha-antiga-123', 'password' => 'curta', 'password_confirmation' => 'curta'])
            ->assertSessionHas('toast');
        $this->assertTrue(Hash::check('senha-antiga-123', $admin->fresh()->password));
        $this->assertSame(0, PlatformAuditLog::query()->count());

        $this->post(route('platform.account.password'), ['current_password' => 'senha-antiga-123', 'password' => 'senha-nova-456', 'password_confirmation' => 'senha-nova-456'])
            ->assertRedirect(route('platform.account.index'))
            ->assertSessionHas('toast', ['success', 'Senha trocada. As outras sessões foram encerradas.']);

        $this->assertTrue(Hash::check('senha-nova-456', $admin->fresh()->password));
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'account.password_changed', 'platform_admin_id' => $admin->id]);
        $this->assertStringNotContainsString('senha-nova-456', (string) PlatformAuditLog::query()->first()->getRawOriginal('changes'));

        // A sessão atual continua
        $this->get(route('platform.account.index'))->assertOk();
    }

    public function test_logout_other_devices_invalidates_other_sessions_and_keeps_this_one(): void
    {
        $admin = PlatformAdmin::factory()->create(['password' => 'senha-segura-123']);
        $otherDeviceFingerprint = EnsurePlatformAdminIsActive::passwordFingerprint($admin);

        $this->actingAs($admin, 'platform')->get(route('platform.account.index'))->assertOk();

        $this->post(route('platform.account.sessions'), ['current_password' => 'errada'])
            ->assertSessionHas('toast', ['danger', 'Senha atual incorreta.']);

        $this->post(route('platform.account.sessions'), ['current_password' => 'senha-segura-123'])
            ->assertSessionHas('toast', ['success', 'Pronto: as outras sessões foram encerradas.']);

        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'account.sessions_revoked', 'platform_admin_id' => $admin->id]);
        $this->assertTrue(Hash::check('senha-segura-123', $admin->fresh()->password));
        $this->assertNotSame($otherDeviceFingerprint, EnsurePlatformAdminIsActive::passwordFingerprint($admin->fresh()));

        // Esta sessão segue valendo
        $this->get(route('platform.dashboard'))->assertOk();

        // "Outro dispositivo": sessão com a impressão da senha anterior cai com 404 e sai do guard
        $this->flushSession();
        $this->actingAs($admin->fresh(), 'platform')
            ->withSession([EnsurePlatformAdminIsActive::PASSWORD_HASH_KEY => $otherDeviceFingerprint, EnsurePlatformAdminIsActive::LAST_ACTIVITY_KEY => now()->getTimestamp()])
            ->get(route('platform.dashboard'))
            ->assertNotFound();
        $this->assertGuest('platform');
    }

    public function test_session_expires_after_idle_time_and_returns_to_login(): void
    {
        $admin = PlatformAdmin::factory()->create();
        $this->actingAs($admin, 'platform')->get(route('platform.dashboard'))->assertOk();

        $this->travel(29)->minutes();
        $this->get(route('platform.dashboard'))->assertOk();

        // A atividade renova o prazo: 29 min depois do último clique ainda vale
        $this->travel(29)->minutes();
        $this->get(route('platform.dashboard'))->assertOk();

        $this->travel(31)->minutes();
        $this->get(route('platform.customers.index'))->assertRedirect(route('platform.login'));
        $this->assertGuest('platform');

        $this->get(route('platform.login'))->assertOk()->assertSee('Sua sessão expirou por inatividade');
        $this->get(route('platform.dashboard'))->assertNotFound();
    }

    public function test_idle_time_is_configurable(): void
    {
        config(['rifa.platform_idle_minutes' => 5]);
        $admin = PlatformAdmin::factory()->create();
        $this->actingAs($admin, 'platform')->get(route('platform.dashboard'))->assertOk();

        $this->travel(6)->minutes();
        $this->post(route('platform.logout'))->assertRedirect(route('platform.login'));
        $this->assertGuest('platform');
    }

    public function test_login_starts_a_fresh_session_clock(): void
    {
        PlatformAdmin::factory()->create(['email' => 'dona@equipe.com', 'password' => 'senha-segura-123']);

        $this->post(route('platform.login.attempt'), ['email' => 'dona@equipe.com', 'password' => 'senha-segura-123'])
            ->assertRedirect(route('platform.dashboard'))
            ->assertSessionHas(EnsurePlatformAdminIsActive::LAST_ACTIVITY_KEY)
            ->assertSessionHas(EnsurePlatformAdminIsActive::PASSWORD_HASH_KEY);

        $this->get(route('platform.dashboard'))->assertOk();
        $this->travel(31)->minutes();
        $this->get(route('platform.dashboard'))->assertRedirect(route('platform.login'));
    }
}
