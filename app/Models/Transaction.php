<?php

namespace App\Models;

use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\Platform\MercadoPagoPlatformGateway;
use App\Services\Gateways\Platform\PlatformGateways;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Taxa de liberação recebida pela plataforma. gateway = chave do registro rifa.platform_gateways ("mercadopago", "asaas")
 * ou "manual"; as linhas antigas do Mercado Pago têm "MP" (aceito na leitura). status = valor cru do gateway;
 * gateway_status = status comum (GatewayPaymentStatus).
 */
class Transaction extends Model
{
    use HasFactory;

    /** Valor de transactions.gateway gravado pelo Mercado Pago antes do registro de gateways da plataforma. */
    public const LEGACY_MERCADOPAGO_GATEWAY = 'MP';

    protected $fillable = ['raffle_id', 'gateway', 'status', 'gateway_status', 'gateway_reference', 'payload'];

    public function raffle(): BelongsTo
    {
        return $this->belongsTo(Raffle::class, 'raffle_id');
    }

    /** Valores de transactions.gateway que correspondem à chave do registro (o Mercado Pago inclui o legado "MP"). */
    public static function storedGatewaysFor(string $key): array
    {
        return $key === MercadoPagoPlatformGateway::KEY ? [$key, self::LEGACY_MERCADOPAGO_GATEWAY] : [$key];
    }

    /** Tarifas cobradas no gateway da chave do registro (aceita "MP" para o Mercado Pago). */
    public function scopeForGateway(Builder $query, string $key): Builder
    {
        return $query->whereIn($query->qualifyColumn('gateway'), self::storedGatewaysFor($key));
    }

    /** Chave do registro do gateway em que a tarifa foi cobrada; null = manual/cupom ou fora do registro. */
    public function gatewayKey(): ?string
    {
        return app(PlatformGateways::class)->keyFor($this->gateway);
    }

    /** Nome do gateway para exibição (o valor gravado quando não está no registro, ex.: "manual"). */
    public function gatewayLabel(): string
    {
        $key = $this->gatewayKey();

        if ($key === null) {
            return (string) ($this->gateway ?: '—');
        }

        return app(PlatformGateways::class)->classFor($key)::fromAccount(null)->label();
    }

    /** Status comum (gateway_status); null quando ainda não foi normalizado. */
    public function paymentStatus(): ?GatewayPaymentStatus
    {
        return GatewayPaymentStatus::tryFrom((string) $this->gateway_status);
    }
}
