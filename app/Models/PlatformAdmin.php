<?php

namespace App\Models;

use App\Enums\PlatformRole;
use App\Notifications\PlatformAdminPasswordLink;
use Database\Factories\PlatformAdminFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Usuário da gestão da plataforma (guard "platform"). Nunca é um dono de rifa: tabela, guard e sessão próprios.
 * Criado só por "php artisan platform:create-admin" ou por convite de um Owner (tela Equipe).
 * Sempre existe ao menos um Owner ativo: isLastActiveOwner() impede desativar ou rebaixar o último.
 */
class PlatformAdmin extends Authenticatable
{
    /** @use HasFactory<PlatformAdminFactory> */
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role', 'last_login_at', 'last_login_ip', 'disabled_at'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'role' => PlatformRole::class,
            'two_factor_secret' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    public function isOwner(): bool
    {
        return $this->role === PlatformRole::Owner;
    }

    /** Owner ativo e único: desativar ou rebaixar deixaria a gestão sem ninguém para cuidar da equipe. */
    public function isLastActiveOwner(): bool
    {
        return $this->isOwner() && ! $this->isDisabled()
            && self::query()->activeOwners()->whereKeyNot($this->getKey())->doesntExist();
    }

    /** Convidado que ainda não entrou nenhuma vez. */
    public function isPendingInvitation(): bool
    {
        return $this->last_login_at === null;
    }

    /** @param  Builder<self>  $query */
    public function scopeActiveOwners(Builder $query): void
    {
        $query->where('role', PlatformRole::Owner->value)->whereNull('disabled_at');
    }

    /** Link para definir a senha (convite ou redefinição por um Owner): nunca o e-mail padrão do Laravel. */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new PlatformAdminPasswordLink($token));
    }

    /** Usuário ativo com o papel que permite a ação (usado pelos Gates platform.*). */
    public function canPerform(string $ability): bool
    {
        return ! $this->isDisabled() && $this->role->allows($ability);
    }

    /** Primeiro nome, para a topbar. */
    public function shortName(): string
    {
        return (string) strtok(trim((string) $this->name), ' ') ?: (string) $this->email;
    }

    /** Iniciais para o avatar (até 2 letras). */
    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim((string) $this->name)) ?: [];
        $initials = mb_substr($parts[0] ?? '', 0, 1).(count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '');

        return mb_strtoupper($initials !== '' ? $initials : mb_substr((string) $this->email, 0, 1));
    }
}
