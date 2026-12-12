<?php

namespace App\Enums;

/**
 * Papel do usuário da gestão da plataforma. As permissões viram Gates em AppServiceProvider (PlatformRole::abilities()).
 */
enum PlatformRole: string
{
    /** Tudo, inclusive equipe e configurações. */
    case Owner = 'owner';

    /** Financeiro (tarifas, cupons e pagamentos) + leitura de donos e rifas. */
    case Finance = 'finance';

    /** Donos e rifas: ler, bloquear, redefinir senha. Sem dinheiro nem configurações. */
    case Support = 'support';

    public function label(): string
    {
        return __('platform.roles.'.$this->value);
    }

    /**
     * Gate => papéis que podem. Toda rota de escrita da gestão usa um destes Gates em "can:".
     *
     * @return array<string, list<self>>
     */
    public static function abilities(): array
    {
        $everyone = self::cases();

        return [
            'platform.dashboard' => $everyone,
            'platform.customers.view' => $everyone,
            'platform.customers.manage' => [self::Owner, self::Support],
            'platform.customers.impersonate' => [self::Owner],
            'platform.raffles.view' => $everyone,
            'platform.raffles.manage' => [self::Owner, self::Support],
            'platform.raffles.delete' => [self::Owner],
            'platform.finance.view' => [self::Owner, self::Finance],
            'platform.finance.manage' => [self::Owner, self::Finance],
            'platform.payments.view' => [self::Owner, self::Finance],
            'platform.payments.manage' => [self::Owner, self::Finance],
            'platform.coupons.manage' => [self::Owner, self::Finance],
            'platform.settings.manage' => [self::Owner],
            'platform.operations.view' => [self::Owner],
            'platform.operations.manage' => [self::Owner],
            'platform.team.manage' => [self::Owner],
            'platform.audit.view' => [self::Owner],
            'platform.account.manage' => $everyone,
        ];
    }

    public function allows(string $ability): bool
    {
        return in_array($this, self::abilities()[$ability] ?? [], true);
    }
}
