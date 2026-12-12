<?php

namespace App\Services;

use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Services\Gateways\GatewayPayment;

/**
 * Taxa que o dono paga à plataforma para liberar a rifa: valor, referência da cobrança e a conferência do pagamento.
 */
class ReleaseFee
{
    /** Prefixo da referência das cobranças de liberação ("rl:{raffle_id}"). */
    public const REFERENCE_PREFIX = 'rl:';

    /** Folga de arredondamento ao comparar o valor pago com a taxa. */
    private const AMOUNT_TOLERANCE = 0.005;

    /** Valor a pagar: tarifa menos o desconto do cupom aplicado. */
    public static function amount(Raffle $raffle): float
    {
        $fee = self::beforeDiscount($raffle);

        return round(max(0, $fee - self::discount($raffle, $fee)), 2);
    }

    /** Tarifa de liberação sem cupom (com mínimo e teto, ver PlatformSetting::releaseFee()). */
    public static function beforeDiscount(Raffle $raffle): float
    {
        return PlatformSetting::releaseFee((int) $raffle->total_numbers, (float) $raffle->number_price, $raffle->currency);
    }

    /** Desconto do cupom aplicado na rifa (0 sem cupom ou com cupom desativado/vencido). */
    public static function discount(Raffle $raffle, ?float $fee = null): float
    {
        return $raffle->usableCoupon()?->discountFor($fee ?? self::beforeDiscount($raffle)) ?? 0.0;
    }

    /** Referência das cobranças de liberação criadas pelos gateways da plataforma. */
    public static function reference(Raffle $raffle): string
    {
        return self::REFERENCE_PREFIX.$raffle->id;
    }

    /**
     * Id da rifa na referência de uma cobrança de liberação ("rl:{id}"; com $acceptLegacyReference, também o id puro
     * das cobranças antigas do Mercado Pago). null = não é cobrança de liberação.
     */
    public static function raffleIdFromReference(?string $reference, bool $acceptLegacyReference = false): ?int
    {
        $reference = (string) $reference;

        if (str_starts_with($reference, self::REFERENCE_PREFIX)) {
            $reference = substr($reference, strlen(self::REFERENCE_PREFIX));
        } elseif (! $acceptLegacyReference) {
            return null;
        }

        return ctype_digit($reference) && (int) $reference > 0 ? (int) $reference : null;
    }

    /**
     * O pagamento libera a rifa: aprovado na API, com a referência da rifa ("rl:{id}"; com $acceptLegacyReference,
     * também o id puro das cobranças antigas do Mercado Pago), em BRL e com valor que cobre a taxa de agora.
     */
    public static function isPaidBy(Raffle $raffle, GatewayPayment $payment, bool $acceptLegacyReference = false): bool
    {
        $references = [self::reference($raffle)];
        if ($acceptLegacyReference) {
            $references[] = (string) $raffle->id;
        }

        return $payment->isApproved()
            && in_array((string) $payment->externalReference, $references, true)
            && $payment->currency === PlatformSetting::FEE_CURRENCY
            && $payment->amount + self::AMOUNT_TOLERANCE >= self::amount($raffle);
    }
}
