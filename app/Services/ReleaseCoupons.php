<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Platform\PlatformRaffleActions;
use Illuminate\Support\Facades\DB;

/**
 * Cupom de desconto aplicado pelo dono na tela de pagamento da liberação (/admin/{id}/checkout).
 * O limite de usos é conferido com o cupom travado (lockForUpdate), para dois donos não passarem do limite ao mesmo tempo.
 * Quando o desconto cobre toda a tarifa, a rifa é liberada sem passar por gateway (transação manual "coupon").
 */
class ReleaseCoupons
{
    /**
     * @return 'ok'|'invalid'|'disabled'|'expired'|'exhausted'|'unavailable'
     */
    public function apply(Raffle $raffle, string $code): string
    {
        $code = Coupon::normalizeCode($code);
        if ($code === '') {
            return 'invalid';
        }

        return DB::transaction(function () use ($raffle, $code): string {
            $raffle = Raffle::query()->lockForUpdate()->findOrFail($raffle->getKey());
            if ($raffle->status !== Raffle::STATUS_AWAITING_PAYMENT || $raffle->isSuspended()) {
                return 'unavailable';
            }

            $coupon = Coupon::query()->where('code', $code)->lockForUpdate()->first();

            return match (true) {
                $coupon === null => 'invalid',
                $coupon->isDisabled() => 'disabled',
                $coupon->isExpired() => 'expired',
                $raffle->coupon_id === $coupon->id => 'ok',
                $coupon->isExhausted() => 'exhausted',
                default => $this->attach($raffle, $coupon),
            };
        });
    }

    /** Tira o cupom da rifa (só antes de pagar): o uso volta a ficar disponível. */
    public function remove(Raffle $raffle): void
    {
        if ($raffle->status === Raffle::STATUS_AWAITING_PAYMENT && $raffle->coupon_id !== null) {
            $raffle->forceFill(['coupon_id' => null])->save();
        }
    }

    /**
     * Libera a rifa sem cobrança quando o cupom cobre toda a tarifa. Retorna se a rifa foi liberada agora.
     */
    public function releaseIfFree(Raffle $raffle): bool
    {
        return DB::transaction(function () use ($raffle): bool {
            $raffle = Raffle::query()->lockForUpdate()->findOrFail($raffle->getKey());
            $coupon = $raffle->usableCoupon();

            if ($raffle->status !== Raffle::STATUS_AWAITING_PAYMENT || $raffle->isSuspended() || $coupon === null
                || ReleaseFee::amount($raffle) > 0) {
                return false;
            }

            Transaction::query()->create([
                'raffle_id' => $raffle->id,
                'gateway' => PlatformRaffleActions::GATEWAY_MANUAL,
                'status' => 'approved',
                'gateway_status' => GatewayPaymentStatus::Approved->value,
                'gateway_reference' => 'coupon-'.$raffle->id.'-'.$coupon->id,
                'payload' => json_encode([
                    'manual' => true,
                    'kind' => PlatformRaffleActions::KIND_COUPON,
                    'transaction_amount' => 0,
                    'coupon_id' => $coupon->id,
                    'coupon_code' => $coupon->code,
                    'fee' => ReleaseFee::beforeDiscount($raffle),
                ], JSON_UNESCAPED_UNICODE),
            ]);

            $raffle->update(['status' => Raffle::STATUS_ACTIVE]);

            return true;
        });
    }

    private function attach(Raffle $raffle, Coupon $coupon): string
    {
        $raffle->forceFill(['coupon_id' => $coupon->id])->save();

        return 'ok';
    }
}
