<?php

namespace App\Models;

use App\Services\Gateways\MercadoPagoGateway;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Conta do dono num gateway de pagamento (uma por gateway). As credenciais ficam criptografadas.
 *
 * @property array{access_token?: string|null, refresh_token?: string|null, manual_access_token?: string|null, api_key?: string|null, webhook_token?: string|null, webhook_id?: string|null, webhook_secret?: string|null, pix_requires_tax_id?: string|null}|null $credentials
 */
class GatewayAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_id', 'gateway', 'external_account_id', 'credentials', 'public_key',
        'token_expires_at', 'token_error_at', 'is_active',
    ];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'token_expires_at' => 'datetime',
            'token_error_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(NumberPayment::class, 'gateway_account_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForGateway(Builder $query, string $gateway): Builder
    {
        return $query->where('gateway', $gateway);
    }

    /** Valor de uma credencial (string vazia quando não existe). */
    public function credential(string $key): string
    {
        return (string) ($this->credentials[$key] ?? '');
    }

    /** Tem alguma credencial para cobrar (token do OAuth, token colado manualmente ou chave de API). */
    public function hasCredentials(): bool
    {
        return $this->credential('access_token') !== ''
            || $this->credential('manual_access_token') !== ''
            || $this->credential('api_key') !== '';
    }

    /**
     * Acrescenta (ou troca) credenciais sem mexer nas outras; null apaga a credencial. Só em conta conectada.
     *
     * @param  array<string, string|null>  $credentials
     */
    public function mergeCredentials(array $credentials): void
    {
        $merged = array_filter(array_merge($this->credentials ?? [], $credentials), fn (mixed $value): bool => $value !== null);
        $this->forceFill(['credentials' => $merged])->save();
    }

    /** Conta do dono no gateway (null = nunca conectou). */
    public static function of(Customer $owner, string $gateway): ?self
    {
        return self::query()->forGateway($gateway)->where('customer_id', $owner->id)->first();
    }

    /** O dono tem outra conta marcada como ativa (o gateway que cobra os novos pagamentos é outro). */
    public static function hasOtherActive(Customer $owner, string $gateway): bool
    {
        return self::query()->active()->where('customer_id', $owner->id)->where('gateway', '!=', $gateway)->exists();
    }

    /**
     * Grava a chave de API conferida pelo gateway na conta do dono. A conta só vira a ativa se nenhuma outra estiver
     * ativa (conectar um segundo gateway não troca sozinho onde o dono recebe).
     *
     * @param  array<string, string|null>  $extraCredentials  outras credenciais da conexão (ex.: webhook_token do Asaas)
     */
    public static function storeApiKey(Customer $owner, string $gateway, string $apiKey, ?string $externalAccountId, array $extraCredentials = []): self
    {
        $account = self::of($owner, $gateway) ?? new self(['customer_id' => $owner->id, 'gateway' => $gateway]);
        $account->fill([
            'external_account_id' => (string) $externalAccountId === '' ? null : $externalAccountId,
            'credentials' => array_merge($extraCredentials, ['api_key' => $apiKey]),
            'token_error_at' => null,
            'is_active' => $account->is_active || ! self::hasOtherActive($owner, $gateway),
        ]);
        $account->save();

        return $account;
    }

    /** Apaga as credenciais do dono no gateway e tira a conta de ativa; a conta fica (os pagamentos antigos apontam para ela). */
    public static function clearCredentials(Customer $owner, string $gateway): void
    {
        self::of($owner, $gateway)?->forceFill([
            'external_account_id' => null,
            'credentials' => null,
            'public_key' => null,
            'token_expires_at' => null,
            'token_error_at' => null,
            'is_active' => false,
        ])->save();
    }

    /**
     * Grava na conta mercadopago do dono as credenciais (access_token/refresh_token do OAuth, manual_access_token colado)
     * e os atributos informados (external_account_id, public_key, token_expires_at, token_error_at); o que não vier
     * fica como está (credencial null apaga). Cria a conta só quando há token ou conta identificada; nunca apaga a conta
     * (os pagamentos antigos continuam ligados a ela). is_active acompanha a existência de credenciais, mas não toma o
     * lugar de outro gateway que o dono escolheu como ativo (renovar o token não troca onde ele recebe).
     *
     * @param  array{access_token?: string|null, refresh_token?: string|null, manual_access_token?: string|null}  $credentials
     * @param  array{external_account_id?: string|null, public_key?: string|null, token_expires_at?: mixed, token_error_at?: mixed}  $attributes
     */
    public static function saveMercadoPago(Customer $owner, array $credentials, array $attributes = []): ?self
    {
        $account = self::of($owner, MercadoPagoGateway::KEY);
        $merged = array_map(
            fn (mixed $value): ?string => (string) $value === '' ? null : (string) $value,
            array_merge(['access_token' => null, 'refresh_token' => null, 'manual_access_token' => null], $account?->credentials ?? [], $credentials),
        );
        $hasCredentials = $merged['access_token'] !== null || $merged['manual_access_token'] !== null;
        $externalAccountId = array_key_exists('external_account_id', $attributes)
            ? $attributes['external_account_id']
            : $account?->external_account_id;

        if ($account === null && ! $hasCredentials && (string) $externalAccountId === '') {
            return null;
        }

        $account ??= new self(['customer_id' => $owner->id, 'gateway' => MercadoPagoGateway::KEY]);
        $account->fill(array_merge($attributes, [
            'external_account_id' => (string) $externalAccountId === '' ? null : (string) $externalAccountId,
            'credentials' => $merged,
            'is_active' => $hasCredentials && ! self::hasOtherActive($owner, MercadoPagoGateway::KEY),
        ]));

        if (! $account->exists || $account->isDirty()) {
            $account->save();
        }

        $owner->setRelation('mercadoPagoAccount', $account);

        return $account;
    }
}
