<?php

namespace App\Models;

use App\Notifications\CustomerResetPassword;
use App\Support\Media;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class Customer extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'email', 'name', 'photo', 'phone', 'locale', 'password', 'settings',
        'mp_user_id', 'mp_access_token', 'mp_refresh_token', 'mp_public_key', 'mp_token_expires_at', 'mp_token_error_at',
    ];

    protected $hidden = ['password', 'remember_token', 'mp_access_token', 'mp_refresh_token'];

    /** Colunas mp_* espelhadas em gateway_accounts (escrita dupla até a etapa 6). */
    public const MIRRORED_MERCADO_PAGO_ATTRIBUTES = [
        'settings', 'mp_user_id', 'mp_access_token', 'mp_refresh_token', 'mp_public_key', 'mp_token_expires_at', 'mp_token_error_at',
    ];

    protected static function booted(): void
    {
        static::saved(function (Customer $customer): void {
            if ($customer->isDirty(self::MIRRORED_MERCADO_PAGO_ATTRIBUTES)) {
                GatewayAccount::mirrorMercadoPago($customer);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'mp_access_token' => 'encrypted',
            'mp_refresh_token' => 'encrypted',
            'mp_token_expires_at' => 'datetime',
            'mp_token_error_at' => 'datetime',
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

    /** Conta Mercado Pago conectada pelo botão "Conectar" (OAuth). */
    public function hasMercadoPagoConnected(): bool
    {
        return (string) $this->mp_access_token !== '';
    }

    /**
     * Token usado para cobrar os colaboradores: o do OAuth; senão o colado manualmente nas configurações.
     */
    public function mercadoPagoToken(): string
    {
        return $this->hasMercadoPagoConnected()
            ? (string) $this->mp_access_token
            : $this->settingsArray()['payments']['mercado_pago']['access_token'];
    }

    /** Remove a conexão OAuth (o token manual, se houver, continua valendo). */
    public function disconnectMercadoPago(): void
    {
        $this->forceFill([
            'mp_user_id' => null,
            'mp_access_token' => null,
            'mp_refresh_token' => null,
            'mp_public_key' => null,
            'mp_token_expires_at' => null,
            'mp_token_error_at' => null,
        ])->save();
    }

    /** O Mercado Pago recusou o token do dono (renovação negada ou 401): é preciso reconectar a conta. */
    public function hasMercadoPagoTokenError(): bool
    {
        return $this->mp_token_error_at !== null;
    }

    /** Marca o token como recusado (aviso em Configurações > Pagamentos), mantendo a primeira data. */
    public function markMercadoPagoTokenError(): void
    {
        if ($this->mp_token_error_at === null) {
            $this->forceFill(['mp_token_error_at' => now()])->save();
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
                'mercado_pago' => [
                    'public_key' => (string) data_get($raw, 'payments.mercado_pago.public_key', ''),
                    'access_token' => (string) data_get($raw, 'payments.mercado_pago.access_token', ''),
                ],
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
