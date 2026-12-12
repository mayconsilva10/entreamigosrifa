<?php

namespace App\Services\Gateways;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\MercadoPago;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Registro dos gateways disponíveis (config rifa.payment_gateways: chave => classe).
 */
class PaymentGateways
{
    /**
     * @return array<string, class-string<PaymentGateway>>
     */
    public function all(): array
    {
        return (array) config('rifa.payment_gateways', []);
    }

    /** A chave está no registro. */
    public function has(string $key): bool
    {
        $class = $this->all()[$key] ?? null;

        return $class !== null && is_subclass_of($class, PaymentGateway::class);
    }

    /**
     * Classe do gateway pela chave (para os métodos estáticos, como mapStatus).
     *
     * @return class-string<PaymentGateway>
     */
    public function classFor(string $key): string
    {
        if (! $this->has($key)) {
            throw new InvalidArgumentException('Gateway de pagamento desconhecido: '.$key);
        }

        return $this->all()[$key];
    }

    /** Gateway pela chave, ligado às credenciais do dono. */
    public function get(string $key, Customer $owner): PaymentGateway
    {
        $class = $this->classFor($key);

        return new $class($owner);
    }

    /**
     * Gateway em que o pagamento foi criado, com as credenciais do dono da rifa (pagamentos antigos continuam sendo
     * consultados onde nasceram, mesmo que o dono tenha trocado de gateway). null sem dono ou com gateway fora do registro.
     */
    public function forPayment(NumberPayment $payment): ?PaymentGateway
    {
        $payment->loadMissing('raffle.customer');
        $owner = $payment->raffle?->customer;
        $key = (string) ($payment->gateway ?: NumberPayment::DEFAULT_GATEWAY);

        return $owner !== null && $this->has($key) ? $this->get($key, $owner) : null;
    }

    /** Gateway que cobra os números da rifa na conta do dono; null = rifa não pagável ou dono sem gateway (Pix manual). */
    public function forRaffle(?Raffle $raffle): ?PaymentGateway
    {
        return MercadoPago::isPayableRaffle($raffle) ? $this->forOwner($raffle->customer) : null;
    }

    /**
     * Gateway que cobra os novos pagamentos do dono; null = sem gateway conectado (a página cai no Pix manual).
     * Vale o escolhido como ativo (gateway_accounts.is_active) se ainda estiver conectado; senão o primeiro conectado,
     * na ordem do registro (ex.: o ativo perdeu as credenciais).
     */
    public function forOwner(?Customer $owner): ?PaymentGateway
    {
        if ($owner === null) {
            return null;
        }

        $activeKeys = GatewayAccount::query()->active()->where('customer_id', $owner->id)->pluck('gateway')->all();
        $keys = array_keys($this->all());
        $ordered = array_merge(array_values(array_intersect($keys, $activeKeys)), array_values(array_diff($keys, $activeKeys)));

        foreach ($ordered as $key) {
            $gateway = $this->get($key, $owner);

            if ($gateway->isConnected()) {
                return $gateway;
            }
        }

        return null;
    }

    /**
     * Todos os gateways do registro ligados ao dono, na ordem do registro (cards de Configurações > Pagamentos).
     *
     * @return array<string, PaymentGateway>
     */
    public function allFor(Customer $owner): array
    {
        $gateways = [];
        foreach (array_keys($this->all()) as $key) {
            $gateways[$key] = $this->get($key, $owner);
        }

        return $gateways;
    }

    /**
     * Marca o gateway como o que cobra os novos pagamentos do dono (só um ativo por vez). false = gateway fora do
     * registro ou sem credenciais. Pagamentos já criados continuam no gateway em que nasceram.
     */
    public function activate(Customer $owner, string $key): bool
    {
        if (! $this->has($key) || ! $this->get($key, $owner)->isConnected()) {
            return false;
        }

        DB::transaction(function () use ($owner, $key): void {
            GatewayAccount::query()->where('customer_id', $owner->id)->where('gateway', '!=', $key)->update(['is_active' => false]);
            GatewayAccount::query()->updateOrCreate(['customer_id' => $owner->id, 'gateway' => $key], ['is_active' => true]);
        });

        return true;
    }

    /**
     * Conta recebedora conectada hoje pelo dono em cada gateway do registro (null = nenhuma): um pendente gerado em
     * outra conta não tem baixa automática e pede conferência manual.
     *
     * @return array<string, string|null>
     */
    public function accountsOf(?Customer $owner): array
    {
        $accounts = [];
        foreach (array_keys($this->all()) as $key) {
            $accounts[$key] = $owner === null ? null : $this->get($key, $owner)->accountId();
        }

        return $accounts;
    }

    /** Nome do gateway para exibir (a chave crua quando ele saiu do registro). */
    public function labelFor(string $key, Customer $owner): string
    {
        return $this->has($key) ? $this->get($key, $owner)->label() : $key;
    }
}
