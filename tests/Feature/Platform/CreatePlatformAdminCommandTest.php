<?php

namespace Tests\Feature\Platform;

use App\Enums\PlatformRole;
use App\Models\PlatformAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * platform:create-admin: único jeito de criar o primeiro usuário da gestão.
 */
class CreatePlatformAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD_PROMPT = 'Senha (mínimo 12 caracteres; vazio = gerar uma)';

    public function test_creates_admin_with_typed_password_and_audits_it(): void
    {
        $this->artisan('platform:create-admin', ['email' => 'Dono@Example.com', '--name' => 'Dono da Plataforma'])
            ->expectsQuestion(self::PASSWORD_PROMPT, 'uma-senha-bem-longa')
            ->assertSuccessful();

        $admin = PlatformAdmin::query()->where('email', 'dono@example.com')->firstOrFail();
        $this->assertSame('Dono da Plataforma', $admin->name);
        $this->assertSame(PlatformRole::Owner, $admin->role);
        $this->assertTrue(Hash::check('uma-senha-bem-longa', $admin->password));
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'admin.created', 'subject_id' => $admin->id, 'platform_admin_id' => null]);
    }

    public function test_generates_password_when_none_is_typed(): void
    {
        $this->artisan('platform:create-admin', ['email' => 'suporte@example.com', '--role' => 'support'])
            ->expectsQuestion(self::PASSWORD_PROMPT, '')
            ->expectsOutputToContain('Senha gerada')
            ->assertSuccessful();

        $admin = PlatformAdmin::query()->where('email', 'suporte@example.com')->firstOrFail();
        $this->assertSame(PlatformRole::Support, $admin->role);
        $this->assertSame('suporte', $admin->name);
    }

    public function test_rejects_duplicate_email_invalid_role_and_short_password(): void
    {
        PlatformAdmin::factory()->create(['email' => 'existe@example.com']);

        $this->artisan('platform:create-admin', ['email' => 'existe@example.com'])->assertFailed();
        $this->artisan('platform:create-admin', ['email' => 'novo@example.com', '--role' => 'root'])->assertFailed();
        $this->artisan('platform:create-admin', ['email' => 'novo@example.com'])
            ->expectsQuestion(self::PASSWORD_PROMPT, 'curta')
            ->assertFailed();

        $this->assertSame(1, PlatformAdmin::query()->count());
    }
}
