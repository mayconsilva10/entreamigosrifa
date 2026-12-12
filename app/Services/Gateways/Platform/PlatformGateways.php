<?php

namespace App\Services\Gateways\Platform;

use App\Models\PlatformGatewayAccount;
use App\Models\Transaction;
use InvalidArgumentException;

/**
 * Registro dos gateways em que a plataforma recebe a taxa de liberação (config rifa.platform_gateways: chave => classe).
 * As credenciais vêm de platform_gateway_accounts (gestão); o .env do Mercado Pago é a reserva enquanto não há conta ativa.
 */
class PlatformGateways
{
    /**
     * @return array<string, class-string<PlatformGateway>>
     */
    public function all(): array
    {
        return (array) config('rifa.platform_gateways', []);
    }

    /** A chave está no registro. */
    public function has(string $key): bool
    {
        $class = $this->all()[$key] ?? null;

        return $class !== null && is_subclass_of($class, PlatformGateway::class);
    }

    /**
     * Classe do gateway pela chave.
     *
     * @return class-string<PlatformGateway>
     */
    public function classFor(string $key): string
    {
        if (! $this->has($key)) {
            throw new InvalidArgumentException('Gateway da plataforma desconhecido: '.$key);
        }

        return $this->all()[$key];
    }

    /**
     * Gateway pela chave com as credenciais da conta salva desse gateway (ativa ou não: cobranças antigas são consultadas
     * no gateway em que foram criadas). Sem conta salva, o Mercado Pago usa o .env.
     */
    public function get(string $key): PlatformGateway
    {
        return $this->classFor($key)::fromAccount(PlatformGatewayAccount::of($key));
    }

    /** Chave do registro para um valor de transactions.gateway (aceita o legado "MP"); null = fora do registro. */
    public function keyFor(?string $storedGateway): ?string
    {
        $key = $storedGateway === Transaction::LEGACY_MERCADOPAGO_GATEWAY ? MercadoPagoPlatformGateway::KEY : (string) $storedGateway;

        return $this->has($key) ? $key : null;
    }

    /**
     * Gateway que cobra as novas taxas de liberação: o da conta marcada como ativa na gestão; sem conta ativa, o
     * Mercado Pago do .env (reserva). null = nenhum configurado (a conta ativa sem credencial válida ou fora do registro não
     * cai na reserva, para nunca cobrar numa conta diferente da escolhida).
     */
    public function active(): ?PlatformGateway
    {
        $account = PlatformGatewayAccount::activeAccount();

        if ($account !== null) {
            if (! $this->has($account->gateway)) {
                return null;
            }

            $gateway = $this->classFor($account->gateway)::fromAccount($account);

            return $gateway->isConfigured() ? $gateway : null;
        }

        if (! $this->has(MercadoPagoPlatformGateway::KEY)) {
            return null;
        }

        $fallback = $this->classFor(MercadoPagoPlatformGateway::KEY)::fromAccount(null);

        return $fallback->isConfigured() ? $fallback : null;
    }
}
