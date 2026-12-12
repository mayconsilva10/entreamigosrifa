<?php

namespace App\Services\Platform;

use App\Enums\PlatformRole;
use App\Models\PlatformAdmin;
use App\Notifications\PlatformAdminPasswordLink;
use App\Services\PlatformAudit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Equipe da gestão (só Owner): convidar, mudar papel, desativar/reativar e reenviar o link de senha.
 * Regra do último Owner: nunca deixa a gestão sem um Owner ativo. Ninguém desativa nem rebaixa a si mesmo.
 * Toda mudança é auditada (team.*) com antes/depois; senhas e tokens nunca entram na auditoria.
 * O link de senha é de uso único e vale 24 h (broker "platform_admins", config/auth.php).
 */
class PlatformTeam
{
    public const BROKER = 'platform_admins';

    /** @return Collection<int, PlatformAdmin> */
    public function members(): Collection
    {
        return PlatformAdmin::query()
            ->orderByRaw('disabled_at is not null')
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'last_login_at', 'last_login_ip', 'disabled_at', 'created_at']);
    }

    /** Cria o usuário com senha aleatória inutilizável e envia o link para ele definir a própria senha. */
    public function invite(string $name, string $email, PlatformRole $role): PlatformAdmin
    {
        $admin = PlatformAdmin::query()->create([
            'name' => $name,
            'email' => Str::lower($email),
            'password' => Str::password(48),
            'role' => $role,
        ]);

        $this->sendLink($admin, true);
        PlatformAudit::record('team.invited', $admin, ['after' => ['name' => $admin->name, 'email' => $admin->email, 'role' => $role->value]]);

        return $admin;
    }

    /** Novo link de definição de senha (substitui o anterior). */
    public function resendLink(PlatformAdmin $admin): void
    {
        $this->sendLink($admin, $admin->isPendingInvitation());
        PlatformAudit::record('team.link_sent', $admin, ['email' => $admin->email]);
    }

    /**
     * @return 'ok'|'unchanged'|'self'|'last_owner'
     */
    public function changeRole(PlatformAdmin $actor, PlatformAdmin $admin, PlatformRole $role): string
    {
        return DB::transaction(function () use ($actor, $admin, $role): string {
            $admin = PlatformAdmin::query()->lockForUpdate()->findOrFail($admin->getKey());

            if ($admin->role === $role) {
                return 'unchanged';
            }

            if ($admin->is($actor)) {
                return 'self';
            }

            if ($admin->isLastActiveOwner()) {
                return 'last_owner';
            }

            $before = $admin->role->value;
            $admin->forceFill(['role' => $role])->save();
            PlatformAudit::record('team.role_changed', $admin, ['before' => ['role' => $before], 'after' => ['role' => $role->value]]);

            return 'ok';
        });
    }

    /**
     * Desativa o acesso (sessão aberta cai no próximo clique: EnsurePlatformAdminIsActive). Nada é apagado.
     *
     * @return 'ok'|'unchanged'|'self'|'last_owner'
     */
    public function disable(PlatformAdmin $actor, PlatformAdmin $admin): string
    {
        return DB::transaction(function () use ($actor, $admin): string {
            $admin = PlatformAdmin::query()->lockForUpdate()->findOrFail($admin->getKey());

            if ($admin->isDisabled()) {
                return 'unchanged';
            }

            if ($admin->is($actor)) {
                return 'self';
            }

            if ($admin->isLastActiveOwner()) {
                return 'last_owner';
            }

            $admin->forceFill(['disabled_at' => now(), 'remember_token' => Str::random(60)])->save();
            PlatformAudit::record('team.disabled', $admin, ['before' => ['disabled' => false], 'after' => ['disabled' => true]]);

            return 'ok';
        });
    }

    /** @return 'ok'|'unchanged' */
    public function enable(PlatformAdmin $admin): string
    {
        if (! $admin->isDisabled()) {
            return 'unchanged';
        }

        $admin->forceFill(['disabled_at' => null])->save();
        PlatformAudit::record('team.enabled', $admin, ['before' => ['disabled' => true], 'after' => ['disabled' => false]]);

        return 'ok';
    }

    private function sendLink(PlatformAdmin $admin, bool $invitation): void
    {
        $token = Password::broker(self::BROKER)->createToken($admin);
        $admin->notify(new PlatformAdminPasswordLink($token, $invitation));
    }
}
