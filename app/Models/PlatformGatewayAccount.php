<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Conta da plataforma num gateway que recebe a taxa de liberação (uma por gateway, no máximo uma ativa).
 * As credenciais ficam criptografadas e nunca voltam para a tela (só o final, via credentialSuffix).
 *
 * Chaves de credentials por gateway: Mercado Pago access_token + webhook_secret; Asaas api_key + webhook_token + webhook_id;
 * Stripe secret_key + webhook_secret.
 *
 * @property array{access_token?: string|null, webhook_secret?: string|null, api_key?: string|null, webhook_token?: string|null, webhook_id?: string|null, secret_key?: string|null}|null $credentials
 */
class PlatformGatewayAccount extends Model
{
    use HasFactory;

    protected $fillable = ['gateway', 'credentials', 'public_key', 'external_account_id', 'is_active', 'connected_by'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'is_active' => 'boolean',
        ];
    }

    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(PlatformAdmin::class, 'connected_by');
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

    /** Últimos caracteres de uma credencial para a tela ("final 1234"); vazio quando não existe. */
    public function credentialSuffix(string $key, int $length = 4): string
    {
        $value = $this->credential($key);

        return $value === '' ? '' : mb_substr($value, -$length);
    }

    /** Conta salva da plataforma no gateway (null = nunca conectou). */
    public static function of(string $gateway): ?self
    {
        return self::query()->forGateway($gateway)->first();
    }

    /** Conta marcada como ativa (a que cobra as novas taxas); null = nenhuma escolhida. */
    public static function activeAccount(): ?self
    {
        return self::query()->active()->orderByDesc('id')->first();
    }

    /** Torna esta conta a única ativa. */
    public function activate(): void
    {
        DB::transaction(function (): void {
            self::query()->whereKeyNot($this->getKey())->active()->update(['is_active' => false]);
            $this->forceFill(['is_active' => true])->save();
        });
    }
}
