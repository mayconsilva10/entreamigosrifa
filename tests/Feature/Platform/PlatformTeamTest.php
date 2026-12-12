<?php

namespace Tests\Feature\Platform;

use App\Enums\PlatformRole;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Notifications\PlatformAdminPasswordLink;
use App\Services\Platform\PlatformTeam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Equipe da gestão: só Owner, convite com link de senha de uso único que expira em 24 h, mudança de papel,
 * desativar/reativar e a regra do último Owner (nunca fica sem Owner ativo). Tudo auditado.
 */
class PlatformTeamTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
    }

    private function inviteAndCaptureToken(string $email = 'nova@equipe.com', string $role = 'finance'): string
    {
        $this->post(route('platform.team.invite'), ['name' => 'Nova Pessoa', 'email' => $email, 'role' => $role])
            ->assertRedirect(route('platform.team.index'));

        $token = '';
        Notification::assertSentTo(PlatformAdmin::query()->where('email', $email)->firstOrFail(), PlatformAdminPasswordLink::class,
            function (PlatformAdminPasswordLink $notification) use (&$token): bool {
                $token = $notification->token;

                return $notification->invitation;
            });

        return $token;
    }

    public function test_only_owner_manages_the_team(): void
    {
        $target = PlatformAdmin::factory()->support()->create();

        $this->get(route('platform.team.index'))->assertNotFound();

        foreach ([PlatformAdmin::factory()->finance()->create(), PlatformAdmin::factory()->support()->create()] as $admin) {
            $this->actingAs($admin, 'platform');
            $this->get(route('platform.team.index'))->assertForbidden();
            $this->post(route('platform.team.invite'), ['name' => 'X', 'email' => 'x@x.com', 'role' => 'owner'])->assertForbidden();
            $this->post(route('platform.team.role', $target), ['role' => 'owner'])->assertForbidden();
            $this->post(route('platform.team.disable', $target))->assertForbidden();
            $this->post(route('platform.team.link', $target))->assertForbidden();
        }

        $this->assertSame(PlatformRole::Support, $target->fresh()->role);
        $this->assertDatabaseMissing('platform_admins', ['email' => 'x@x.com']);
        Notification::assertNothingSent();
    }

    public function test_owner_sees_members_and_the_team_menu(): void
    {
        $owner = PlatformAdmin::factory()->create(['name' => 'Ana Dona']);
        PlatformAdmin::factory()->support()->create(['name' => 'Beto Suporte', 'email' => 'beto@equipe.com']);
        PlatformAdmin::factory()->finance()->disabled()->create(['name' => 'Caio Antigo']);

        $this->actingAs($owner, 'platform')->get(route('platform.team.index'))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
            ->assertSee('Membros da equipe')
            ->assertSee('Beto Suporte')
            ->assertSee('beto@equipe.com')
            ->assertSee('Caio Antigo')
            ->assertSee('Desativado')
            ->assertSee('Último proprietário ativo')
            ->assertSee(route('platform.team.index'), false)
            ->assertSee(route('platform.audit.index'), false);
    }

    public function test_invitation_creates_member_with_single_use_link(): void
    {
        $owner = PlatformAdmin::factory()->create();
        $this->actingAs($owner, 'platform');

        $token = $this->inviteAndCaptureToken();
        $member = PlatformAdmin::query()->where('email', 'nova@equipe.com')->firstOrFail();

        $this->assertSame(PlatformRole::Finance, $member->role);
        $this->assertTrue($member->isPendingInvitation());
        $log = PlatformAuditLog::query()->where('action', 'team.invited')->firstOrFail();
        $this->assertSame($owner->id, $log->platform_admin_id);
        $this->assertSame('finance', $log->changes['after']['role']);
        $this->assertStringNotContainsString($token, json_encode($log->changes));

        $mail = (new PlatformAdminPasswordLink($token, true))->toMail($member);
        $this->assertStringNotContainsString(config('rifa.platform_path') ?: 'gestao', $mail->subject);
        $this->assertStringContainsString($token, $mail->actionUrl);

        auth('platform')->logout();
        $this->get(route('platform.password.setup', ['token' => $token, 'email' => $member->email]))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
            ->assertSee('Definir senha');

        $this->post(route('platform.password.setup.store'), [
            'token' => $token, 'email' => $member->email, 'password' => 'curta', 'password_confirmation' => 'curta',
        ])->assertStatus(422);

        $this->post(route('platform.password.setup.store'), [
            'token' => $token, 'email' => $member->email, 'password' => 'nova-senha-123', 'password_confirmation' => 'nova-senha-123',
        ])->assertRedirect(route('platform.login'));

        $this->assertTrue(Hash::check('nova-senha-123', $member->fresh()->password));
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'team.password_set', 'platform_admin_id' => $member->id]);
        $this->get(route('platform.login'))->assertSee('Senha definida');

        // Uso único: o mesmo link não serve de novo
        $this->get(route('platform.password.setup', ['token' => $token, 'email' => $member->email]))->assertNotFound();
        $this->post(route('platform.password.setup.store'), [
            'token' => $token, 'email' => $member->email, 'password' => 'outra-senha-456', 'password_confirmation' => 'outra-senha-456',
        ])->assertNotFound();

        $this->post(route('platform.login.attempt'), ['email' => $member->email, 'password' => 'nova-senha-123'])
            ->assertRedirect(route('platform.dashboard'));
    }

    public function test_invitation_link_expires_after_24_hours(): void
    {
        $this->actingAs(PlatformAdmin::factory()->create(), 'platform');
        $token = $this->inviteAndCaptureToken();
        auth('platform')->logout();

        $this->travel(23)->hours();
        $this->get(route('platform.password.setup', ['token' => $token, 'email' => 'nova@equipe.com']))->assertOk();

        $this->travel(2)->hours();
        $this->get(route('platform.password.setup', ['token' => $token, 'email' => 'nova@equipe.com']))->assertNotFound();
        $this->post(route('platform.password.setup.store'), [
            'token' => $token, 'email' => 'nova@equipe.com', 'password' => 'nova-senha-123', 'password_confirmation' => 'nova-senha-123',
        ])->assertNotFound();
    }

    public function test_invalid_link_is_a_plain_404(): void
    {
        $member = PlatformAdmin::factory()->create();

        $this->get(route('platform.password.setup', ['token' => str_repeat('a', 64), 'email' => $member->email]))->assertNotFound();
        $this->get(route('platform.password.setup', ['token' => str_repeat('a', 64), 'email' => 'ninguem@x.com']))->assertNotFound();
        $this->get(route('platform.password.setup', ['token' => str_repeat('a', 64)]))->assertNotFound();
    }

    public function test_invitation_validates_and_rejects_duplicate_email(): void
    {
        $this->actingAs(PlatformAdmin::factory()->create(['email' => 'dona@equipe.com']), 'platform');

        $this->post(route('platform.team.invite'), ['name' => 'Repetida', 'email' => 'dona@equipe.com', 'role' => 'support'])
            ->assertRedirect(route('platform.team.index'))
            ->assertSessionHas('toast', ['danger', 'Este e-mail já está na equipe.']);
        $this->post(route('platform.team.invite'), ['name' => 'Papel ruim', 'email' => 'novo@equipe.com', 'role' => 'root'])
            ->assertSessionHas('toast');

        $this->assertDatabaseCount('platform_admins', 1);
        $this->assertDatabaseMissing('platform_audit_logs', ['action' => 'team.invited']);
    }

    public function test_last_active_owner_cannot_be_disabled_or_demoted(): void
    {
        $owner = PlatformAdmin::factory()->create();
        $other = PlatformAdmin::factory()->create();
        PlatformAdmin::factory()->disabled()->create();
        $this->actingAs($owner, 'platform');

        // Com dois Owners ativos, dá para rebaixar o outro (auditado com antes/depois)
        $this->post(route('platform.team.role', $other), ['role' => 'support'])->assertSessionHas('toast', ['success', 'Papel alterado.']);
        $this->assertSame(PlatformRole::Support, $other->fresh()->role);
        $log = PlatformAuditLog::query()->where('action', 'team.role_changed')->firstOrFail();
        $this->assertSame(['before' => ['role' => 'owner'], 'after' => ['role' => 'support']], $log->changes);

        // Agora $owner é o último Owner ativo (o desativado não conta) e não muda o próprio acesso
        $this->assertTrue($owner->fresh()->isLastActiveOwner());
        $this->post(route('platform.team.disable', $owner))->assertSessionHas('toast', ['danger', 'Você não pode alterar o próprio acesso. Peça a outro proprietário.']);
        $this->post(route('platform.team.role', $owner), ['role' => 'finance'])->assertSessionHas('toast');

        // A regra vale para qualquer autor (proteção no serviço, além da tela)
        $team = app(PlatformTeam::class);
        $this->assertSame('last_owner', $team->disable($other->fresh(), $owner->fresh()));
        $this->assertSame('last_owner', $team->changeRole($other->fresh(), $owner->fresh(), PlatformRole::Finance));

        $this->assertSame(PlatformRole::Owner, $owner->fresh()->role);
        $this->assertFalse($owner->fresh()->isDisabled());
        $this->assertSame(1, PlatformAuditLog::query()->where('action', 'like', 'team.%')->count());

        // Com outro Owner ativo, o antigo "último" pode ser rebaixado
        $second = PlatformAdmin::factory()->create();
        $this->assertSame('ok', $team->changeRole($second, $owner->fresh(), PlatformRole::Finance));
        $this->assertTrue($second->fresh()->isLastActiveOwner());
    }

    public function test_disable_enable_and_resend_link_are_audited(): void
    {
        $owner = PlatformAdmin::factory()->create();
        $member = PlatformAdmin::factory()->support()->create(['last_login_at' => now()]);
        $this->actingAs($owner, 'platform');

        $this->post(route('platform.team.link', $member))->assertSessionHas('toast', ['success', 'Link de senha enviado para '.$member->email.'.']);
        Notification::assertSentTo($member, PlatformAdminPasswordLink::class, fn (PlatformAdminPasswordLink $notification) => ! $notification->invitation);

        $this->post(route('platform.team.disable', $member))->assertSessionHas('toast', ['success', 'Membro desativado.']);
        $this->assertTrue($member->fresh()->isDisabled());
        $this->post(route('platform.team.link', $member))->assertSessionHas('toast', ['danger', 'Reative o membro antes de enviar um link.']);

        $this->post(route('platform.team.enable', $member))->assertSessionHas('toast', ['success', 'Membro reativado.']);
        $this->assertFalse($member->fresh()->isDisabled());

        $this->assertSame(['team.link_sent', 'team.disabled', 'team.enabled'], PlatformAuditLog::query()->orderBy('id')->pluck('action')->all());
        $this->post(route('platform.team.disable', 999999))->assertNotFound();
    }

    public function test_disabled_member_loses_open_session(): void
    {
        $owner = PlatformAdmin::factory()->create();
        $member = PlatformAdmin::factory()->support()->create();

        $this->actingAs($owner, 'platform')->post(route('platform.team.disable', $member));

        $this->actingAs($member->fresh(), 'platform')->get(route('platform.dashboard'))->assertNotFound();
    }
}
