<?php

namespace Tests\Feature\Platform;

use App\Models\PlatformAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Login da gestão: credenciais certas/erradas, conta desativada, throttle por e-mail + IP, auditoria e last_login_*.
 */
class PlatformLoginTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'senha-segura-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_valid_credentials_sign_in_and_record_last_login(): void
    {
        $this->travelTo(Carbon::parse('2026-11-29 10:00:00'));
        $admin = PlatformAdmin::factory()->create(['email' => 'equipe@example.com']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post(route('platform.login.attempt'), ['email' => 'Equipe@Example.com', 'password' => self::PASSWORD])
            ->assertRedirect(route('platform.dashboard'));

        $this->assertAuthenticatedAs($admin, 'platform');
        $this->assertGuest('admin');
        $admin->refresh();
        $this->assertSame('2026-11-29 10:00:00', $admin->last_login_at->toDateTimeString());
        $this->assertSame('203.0.113.7', $admin->last_login_ip);
        $this->assertDatabaseHas('platform_audit_logs', [
            'platform_admin_id' => $admin->id, 'action' => 'login', 'subject_id' => $admin->id, 'ip' => '203.0.113.7',
        ]);
    }

    public function test_wrong_password_shows_generic_error_and_is_audited(): void
    {
        $admin = PlatformAdmin::factory()->create(['email' => 'equipe@example.com']);

        $this->post(route('platform.login.attempt'), ['email' => 'equipe@example.com', 'password' => 'errada'])
            ->assertOk()
            ->assertSee('E-mail ou senha inválidos.')
            ->assertSee('value="equipe@example.com"', false);

        $this->assertGuest('platform');
        $this->assertDatabaseHas('platform_audit_logs', ['platform_admin_id' => null, 'action' => 'login_failed', 'subject_id' => $admin->id]);
    }

    public function test_unknown_email_gets_the_same_generic_error(): void
    {
        $this->post(route('platform.login.attempt'), ['email' => 'ninguem@example.com', 'password' => self::PASSWORD])
            ->assertOk()
            ->assertSee('E-mail ou senha inválidos.');

        $this->assertGuest('platform');
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'login_failed', 'subject_id' => null]);
    }

    public function test_disabled_admin_cannot_sign_in_and_sees_the_generic_error(): void
    {
        PlatformAdmin::factory()->disabled()->create(['email' => 'saiu@example.com']);

        $this->post(route('platform.login.attempt'), ['email' => 'saiu@example.com', 'password' => self::PASSWORD])
            ->assertOk()
            ->assertSee('E-mail ou senha inválidos.');

        $this->assertGuest('platform');
    }

    public function test_sixth_attempt_in_a_minute_is_throttled_even_with_the_right_password(): void
    {
        PlatformAdmin::factory()->create(['email' => 'equipe@example.com']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post(route('platform.login.attempt'), ['email' => 'equipe@example.com', 'password' => 'errada'])->assertOk();
        }

        $this->post(route('platform.login.attempt'), ['email' => 'equipe@example.com', 'password' => self::PASSWORD])
            ->assertStatus(429)
            ->assertSee('Muitas tentativas.');
        $this->assertGuest('platform');

        $this->travel(61)->seconds();
        $this->post(route('platform.login.attempt'), ['email' => 'equipe@example.com', 'password' => self::PASSWORD])
            ->assertRedirect(route('platform.dashboard'));
    }

    public function test_login_page_has_no_public_signup_or_password_recovery(): void
    {
        $html = $this->get(route('platform.login'))->assertOk()->getContent();

        $this->assertStringContainsString('action="'.route('platform.login.attempt').'"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringNotContainsString('account-recovery', $html);
        $this->assertStringNotContainsString('newCustomer', $html);
    }

    public function test_signed_in_admin_visiting_login_goes_to_dashboard(): void
    {
        $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
            ->get(route('platform.login'))
            ->assertRedirect(route('platform.dashboard'));
    }

    public function test_logout_ends_the_session_and_is_audited(): void
    {
        $admin = PlatformAdmin::factory()->create();

        $this->actingAs($admin, 'platform')
            ->post(route('platform.logout'))
            ->assertRedirect(route('platform.login'));

        $this->assertGuest('platform');
        $this->assertDatabaseHas('platform_audit_logs', ['platform_admin_id' => $admin->id, 'action' => 'logout']);
    }
}
