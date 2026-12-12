<?php

namespace App\Models;

use App\Notifications\CustomerResetPassword;
use App\Services\Gateways\MercadoPagoGateway;
use App\Support\Media;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class Customer extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'email', 'name', 'photo', 'phone', 'locale', 'password', 'settings',
    ];

    protected $hidden = ['password', 'remember_token'];

    /**
     * SQL sobre customers: conta Mercado Pago autorizada pelo OAuth. Os tokens são criptografados; token_expires_at só
     * existe com o OAuth conectado (gravado na autorização/renovação e apagado ao desconectar).
     */
    public const MERCADO_PAGO_OAUTH_SQL = "EXISTS (SELECT 1 FROM gateway_accounts WHERE gateway_accounts.customer_id = customers.id AND gateway_accounts.gateway = 'mercadopago' AND gateway_accounts.token_expires_at IS NOT NULL)";

    /** SQL sobre customers: desde quando o Mercado Pago recusa o token do dono (NULL = sem recusa). */
    public const MERCADO_PAGO_TOKEN_ERROR_SQL = "(SELECT MIN(gateway_accounts.token_error_at) FROM gateway_accounts WHERE gateway_accounts.customer_id = customers.id AND gateway_accounts.gateway = 'mercadopago')";

    protected function casts(): array
    {
        return [
            'blocked_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /** Bloqueado pela gestão da plataforma: não entra no /admin e a sessão aberta cai no próximo request. */
    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    /** Bloqueia o acesso ao /admin (nenhum dado é apagado). */
    public function block(string $reason): void
    {
        $this->forceFill(['blocked_at' => now(), 'blocked_reason' => mb_substr(trim($reason), 0, 500)])->save();
    }

    public function unblock(): void
    {
        $this->forceFill(['blocked_at' => null, 'blocked_reason' => null])->save();
    }

    /** Dono de rifa = cliente com pelo menos uma rifa (colaboradores que só compram números ficam de fora). */
    public function scopeOwners(Builder $query): Builder
    {
        return $query->whereHas('raffles');
    }

    /** Link de redefinição de senha do /admin (e-mail traduzido, nunca cita a gestão). */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new CustomerResetPassword($token));
    }

    /** Conta do dono no Mercado Pago (OAuth e/ou Access Token colado); null = nunca conectou. */
    public function mercadoPagoAccount(): HasOne
    {
        return $this->hasOne(GatewayAccount::class, 'customer_id')->where('gateway', MercadoPagoGateway::KEY);
    }

    /** Conta Mercado Pago conectada pelo botão "Conectar" (OAuth). */
    public function hasMercadoPagoConnected(): bool
    {
        return (string) $this->mercadoPagoAccount?->credential('access_token') !== '';
    }

    /** Access Token colado manualmente nas configurações (vazio sem token manual). */
    public function mercadoPagoManualToken(): string
    {
        return (string) $this->mercadoPagoAccount?->credential('manual_access_token');
    }

    /**
     * Token usado para cobrar os colaboradores: o do OAuth; senão o colado manualmente nas configurações.
     */
    public function mercadoPagoToken(): string
    {
        return $this->hasMercadoPagoConnected()
            ? (string) $this->mercadoPagoAccount?->credential('access_token')
            : $this->mercadoPagoManualToken();
    }

    /** Conta Mercado Pago (user_id) dona do token em uso; null quando ainda não é conhecida. */
    public function mercadoPagoAccountId(): ?string
    {
        $userId = (string) $this->mercadoPagoAccount?->external_account_id;

        return $userId !== '' ? $userId : null;
    }

    /** Remove a conexão OAuth (o token manual, se houver, continua valendo). */
    public function disconnectMercadoPago(): void
    {
        GatewayAccount::saveMercadoPago($this, ['access_token' => null, 'refresh_token' => null], [
            'external_account_id' => null,
            'public_key' => null,
            'token_expires_at' => null,
            'token_error_at' => null,
        ]);
    }

    /** Desde quando o Mercado Pago recusa o token do dono (null = sem recusa). */
    public function mercadoPagoTokenErrorAt(): ?CarbonInterface
    {
        return $this->mercadoPagoAccount?->token_error_at;
    }

    /** O Mercado Pago recusou o token do dono (renovação negada ou 401): é preciso reconectar a conta. */
    public function hasMercadoPagoTokenError(): bool
    {
        return $this->mercadoPagoTokenErrorAt() !== null;
    }

    /** Marca o token como recusado (aviso em Configurações > Pagamentos), mantendo a primeira data. */
    public function markMercadoPagoTokenError(): void
    {
        if ($this->mercadoPagoAccount !== null && ! $this->hasMercadoPagoTokenError()) {
            GatewayAccount::saveMercadoPago($this, [], ['token_error_at' => now()]);
        }
    }

    /**
     * Configurações normalizadas (pagamentos, redes sociais, notificações).
     */
    public function settingsArray(): array
    {
        $raw = json_decode((string) $this->settings, true) ?: [];

        return [
            'payments' => [
                'pix' => [
                    'type_key' => (string) data_get($raw, 'payments.pix.type_key', ''),
                    'pix_key' => (string) data_get($raw, 'payments.pix.pix_key', ''),
                ],
            ],
            'social' => [
                'instagram' => (string) data_get($raw, 'social.instagram', ''),
                'facebook' => (string) data_get($raw, 'social.facebook', ''),
                'youtube' => (string) data_get($raw, 'social.youtube', ''),
                'whats_group' => (string) data_get($raw, 'social.whats_group', ''),
                'whats_support' => (string) data_get($raw, 'social.whats_support', ''),
            ],
            'notification' => [
                'telegram' => [
                    'chat_id' => (string) data_get($raw, 'notification.telegram.chat_id', ''),
                ],
            ],
        ];
    }

    public function saveSettings(array $settings): void
    {
        $this->settings = json_encode($settings);
        $this->save();
    }

    /** Primeiro + segundo nome, como o painel exibia. */
    public function shortName(): string
    {
        $parts = explode(' ', trim((string) $this->name));

        return trim($parts[0].' '.($parts[1] ?? ''));
    }

    /** Foto enviada pelo dono ou, sem foto, um avatar com as iniciais. */
    public function photoUrl(): string
    {
        if (empty($this->photo)) {
            return $this->initialsAvatarUrl();
        }

        return Media::url($this->photo);
    }

    /** Iniciais para o avatar (até 2 letras). */
    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim((string) $this->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = mb_substr($parts[0] ?? '', 0, 1).(count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '');

        if ($initials === '') {
            $initials = mb_substr((string) $this->email, 0, 1);
        }

        return mb_strtoupper($initials !== '' ? $initials : '?');
    }

    /** SVG em data URI: círculo na cor da marca com as iniciais em branco. */
    public function initialsAvatarUrl(): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            .'<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#6366f1"/><stop offset="1" stop-color="#4338ca"/></linearGradient></defs>'
            .'<rect width="64" height="64" fill="url(#g)"/>'
            .'<text x="50%" y="50%" dy=".35em" text-anchor="middle" fill="#fff" font-family="Inter,Segoe UI,Roboto,Arial,sans-serif" font-size="26" font-weight="600">'
            .htmlspecialchars($this->initials(), ENT_QUOTES | ENT_XML1, 'UTF-8')
            .'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    public function formattedPhone(): string
    {
        return self::formatPhone($this->phone);
    }

    /** 18999999999 -> (18) 99999-9999 */
    public static function formatPhone(?string $phone): string
    {
        if (empty($phone)) {
            return '';
        }

        return '('.substr($phone, 0, 2).') '.substr($phone, 2, 5).'-'.substr($phone, 7, 5);
    }

    public static function onlyDigitsPhone(?string $phone): string
    {
        return str_replace(['(', ')', '-', ' '], '', trim((string) $phone));
    }

    /** Contas do dono nos gateways de pagamento. */
    public function gatewayAccounts(): HasMany
    {
        return $this->hasMany(GatewayAccount::class, 'customer_id');
    }

    public function raffles(): HasMany
    {
        return $this->hasMany(Raffle::class, 'customer_id');
    }

    /** Pagamentos de números recebidos nas rifas do dono (customer_id do pagamento é o comprador). */
    public function receivedNumberPayments(): HasManyThrough
    {
        return $this->hasManyThrough(NumberPayment::class, Raffle::class, 'customer_id', 'raffle_id');
    }

    /** Tarifas de liberação das rifas do dono. */
    public function releaseTransactions(): HasManyThrough
    {
        return $this->hasManyThrough(Transaction::class, Raffle::class, 'customer_id', 'raffle_id');
    }
}
