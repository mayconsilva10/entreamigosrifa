<?php

namespace App\Services\Platform;

use App\Models\PlatformAdmin;
use App\Models\PlatformGatewayAccount;
use App\Services\Gateways\Platform\MercadoPagoPlatformGateway;
use App\Services\Gateways\Platform\PlatformGateway;
use App\Services\Gateways\Platform\PlatformGateways;
use App\Services\PlatformAudit;
use Illuminate\Support\Facades\DB;

/**
 * Recebimento da plataforma (gestão > Configurações): conectar, testar e desconectar a conta de cada gateway do registro
 * (config rifa.platform_gateways) e escolher o ativo. As credenciais são conferidas na API antes de salvar e nunca voltam
 * para a tela nem para a auditoria (só o final da chave principal).
 */
class PlatformGatewaySettings
{
    public const CONNECTED = 'connected';

    public const REJECTED = 'rejected';

    public const MISSING = 'missing';

    public const NOT_CONNECTED = 'not_connected';

    public const ACTIVE = 'active';

    public const UNCHANGED = 'unchanged';

    public const ACTIVATED = 'activated';

    public const DISCONNECTED = 'disconnected';

    public const TESTED = 'tested';

    /** Tamanho máximo aceito para cada credencial digitada. */
    public const CREDENTIAL_MAX = 500;

    public function __construct(private PlatformGateways $gateways) {}

    /**
     * Situação de cada gateway do registro, na ordem do registro (gera os cards da tela).
     *
     * @return list<array{key: string, label: string, fields: array<string, bool>, manages_webhook: bool, supports_checkout: bool,
     *     minimum: float, account: PlatformGatewayAccount|null, connected: bool, active: bool, env_fallback: bool}>
     */
    public function overview(): array
    {
        $accounts = PlatformGatewayAccount::query()->with('connectedBy:id,name')->get()->keyBy('gateway');
        $active = PlatformGatewayAccount::activeAccount();
        $cards = [];

        foreach (array_keys($this->gateways->all()) as $key) {
            if (! $this->gateways->has($key)) {
                continue;
            }

            $class = $this->gateways->classFor($key);
            $account = $accounts->get($key);
            $gateway = $class::fromAccount($account);
            $connected = $account !== null && $gateway->isConfigured();

            $cards[] = [
                'key' => $key,
                'label' => $gateway->label(),
                'fields' => $class::credentialFields(),
                'manages_webhook' => $class::managesWebhook(),
                'supports_checkout' => $gateway->supportsCheckout(),
                'minimum' => $gateway->minimumAmount(),
                'account' => $account,
                'connected' => $connected,
                'active' => $connected && $active !== null && $active->is($account),
                'env_fallback' => $account === null && $key === MercadoPagoPlatformGateway::KEY && $gateway->isConfigured(),
            ];
        }

        return $cards;
    }

    /** Chave do gateway que cobra as novas taxas (null = nenhum: nem conta ativa nem .env do Mercado Pago). */
    public function activeKey(): ?string
    {
        return $this->gateways->active()?->key();
    }

    /** Há conta marcada como ativa na gestão (false = vale a reserva do .env, se houver). */
    public function hasActiveAccount(): bool
    {
        return PlatformGatewayAccount::activeAccount() !== null;
    }

    /** A chave existe no registro. */
    public function has(string $key): bool
    {
        return $this->gateways->has($key);
    }

    /**
     * Credenciais digitadas para o gateway (campos de credentialFields, aparados).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    public function credentialsFrom(string $key, array $input): array
    {
        $values = [];
        foreach (array_keys($this->gateways->classFor($key)::credentialFields()) as $field) {
            $values[$field] = trim((string) ($input[$field] ?? ''));
        }

        return $values;
    }

    /**
     * Confere as credenciais na API e salva a conta (criada inativa; a ativa continua ativa). Campo opcional em branco
     * mantém o valor salvo da mesma conta. Outra conta no mesmo gateway apaga antes o webhook da anterior.
     *
     * @param  array<string, string>  $input  credenciais digitadas (credentialsFrom)
     * @return self::CONNECTED|self::REJECTED|self::MISSING
     */
    public function connect(string $key, array $input, PlatformAdmin $admin): string
    {
        $class = $this->gateways->classFor($key);
        $fields = $class::credentialFields();
        $current = PlatformGatewayAccount::of($key);
        $saved = array_map('strval', array_filter((array) $current?->credentials, 'is_scalar'));

        foreach ($fields as $field => $required) {
            if ($required && ($input[$field] ?? '') === '') {
                return self::MISSING;
            }
        }

        $typed = array_filter(array_intersect_key($input, $fields), fn (string $value): bool => $value !== '');
        $candidate = $class::fromAccount(new PlatformGatewayAccount(['gateway' => $key, 'credentials' => $typed]));
        $accountId = $candidate->verifyAccount();

        if ($accountId === null) {
            PlatformAudit::record('platform_gateway.connect_failed', $current, ['after' => ['gateway' => $key]]);

            return self::REJECTED;
        }

        $sameAccount = $current !== null && (string) $current->external_account_id === $accountId;

        if (! $sameAccount && $current !== null && $saved !== []) {
            $class::fromAccount($current)->removeWebhook($saved);
        }

        $known = $sameAccount ? $saved : [];
        $credentials = $typed;
        foreach ($fields as $field => $required) {
            if (! isset($credentials[$field]) && ($known[$field] ?? '') !== '') {
                $credentials[$field] = $known[$field];
            }
        }

        $credentials += $candidate->configureWebhook($known);
        $main = (string) array_key_first($fields);

        DB::transaction(function () use ($key, $current, $credentials, $accountId, $admin, $sameAccount, $main): void {
            $account = $current ?? new PlatformGatewayAccount(['gateway' => $key, 'is_active' => false]);
            $before = $current === null ? [] : [
                'account' => (string) $current->external_account_id,
                'key_suffix' => $current->credentialSuffix($main),
            ];

            $account->fill([
                'credentials' => $credentials,
                'external_account_id' => $accountId,
                'connected_by' => $admin->getKey(),
            ])->save();

            PlatformAudit::record('platform_gateway.connected', $account, [
                'before' => $before,
                'after' => [
                    'gateway' => $key,
                    'account' => $accountId,
                    'key_suffix' => $account->credentialSuffix($main),
                    'same_account' => $sameAccount,
                    'webhook' => ($credentials['webhook_id'] ?? $credentials['webhook_secret'] ?? '') !== '',
                    'active' => (bool) $account->is_active,
                ],
            ], $admin);
        });

        return self::CONNECTED;
    }

    /**
     * Confere na API se a conta salva ainda aceita as credenciais.
     *
     * @return self::TESTED|self::REJECTED|self::NOT_CONNECTED
     */
    public function test(string $key, PlatformAdmin $admin): string
    {
        $account = PlatformGatewayAccount::of($key);
        if ($account === null) {
            return self::NOT_CONNECTED;
        }

        $accountId = $this->gateways->classFor($key)::fromAccount($account)->verifyAccount();
        $ok = $accountId !== null && $accountId === (string) $account->external_account_id;

        PlatformAudit::record('platform_gateway.tested', $account, ['after' => ['gateway' => $key, 'ok' => $ok]], $admin);

        return $ok ? self::TESTED : self::REJECTED;
    }

    /**
     * Torna a conta do gateway a que cobra as novas taxas, depois de conferir as credenciais na API.
     *
     * @return self::ACTIVATED|self::UNCHANGED|self::REJECTED|self::NOT_CONNECTED
     */
    public function activate(string $key, PlatformAdmin $admin): string
    {
        $account = PlatformGatewayAccount::of($key);
        if ($account === null) {
            return self::NOT_CONNECTED;
        }

        $gateway = $this->gateways->classFor($key)::fromAccount($account);
        if (! $gateway->isConfigured()) {
            return self::NOT_CONNECTED;
        }

        $previous = $this->activeKey();
        if ($account->is_active && $previous === $key) {
            return self::UNCHANGED;
        }

        if ($gateway->verifyAccount() === null) {
            return self::REJECTED;
        }

        DB::transaction(function () use ($account, $key, $previous, $admin): void {
            $account->activate();

            PlatformAudit::record('platform_gateway.activated', $account, [
                'before' => ['gateway' => $previous],
                'after' => ['gateway' => $key],
            ], $admin);
        });

        return self::ACTIVATED;
    }

    /**
     * Apaga o webhook criado pela plataforma (melhor esforço) e a conta. A conta ativa não pode ser desconectada: escolha
     * outro gateway antes, para os donos nunca ficarem sem forma de pagar.
     *
     * @return self::DISCONNECTED|self::ACTIVE|self::NOT_CONNECTED
     */
    public function disconnect(string $key, PlatformAdmin $admin): string
    {
        $account = PlatformGatewayAccount::of($key);
        if ($account === null) {
            return self::NOT_CONNECTED;
        }

        if ($account->is_active) {
            return self::ACTIVE;
        }

        $class = $this->gateways->classFor($key);
        $main = (string) array_key_first($class::credentialFields());
        $class::fromAccount($account)->removeWebhook(array_map('strval', array_filter((array) $account->credentials, 'is_scalar')));

        DB::transaction(function () use ($account, $key, $admin, $main): void {
            PlatformAudit::record('platform_gateway.disconnected', $account, [
                'before' => [
                    'gateway' => $key,
                    'account' => (string) $account->external_account_id,
                    'key_suffix' => $account->credentialSuffix($main),
                ],
            ], $admin);

            $account->delete();
        });

        return self::DISCONNECTED;
    }

    /** Gateway pela chave com a conta salva (para a tela). */
    public function gateway(string $key): PlatformGateway
    {
        return $this->gateways->get($key);
    }
}
