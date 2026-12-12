<?php

namespace App\Services\Platform;

use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\MercadoPago;
use App\Services\PlatformAudit;
use Illuminate\Support\Facades\DB;

/**
 * Ações do financeiro sobre uma tarifa de liberação, auditadas com antes/depois:
 * conferir no Mercado Pago (token da plataforma) e marcar como estornada manualmente.
 */
class PlatformFinanceActions
{
    public const CHECK_UNAVAILABLE = 'unavailable';

    public const CHECK_MISMATCH = 'mismatch';

    public const CHECK_RELEASED = 'released';

    public const CHECK_APPROVED_SUSPENDED = 'approved_suspended';

    public const CHECK_UPDATED = 'updated';

    public const CHECK_UNCHANGED = 'unchanged';

    /** Campos do pagamento guardados no payload depois da conferência (nunca o JSON inteiro da API). */
    private const PAYMENT_FIELDS = ['status', 'status_detail', 'payment_method_id', 'payment_type_id', 'transaction_amount', 'currency_id', 'date_created', 'date_approved'];

    public function __construct(private MercadoPago $mercadoPago) {}

    /**
     * Consulta o pagamento e atualiza a situação. Aprovado com a rifa aguardando: libera, igual ao webhook,
     * exceto se a rifa estiver suspensa (a transação fica aprovada e a suspensão é mantida, sem liberar).
     */
    public function check(Transaction $transaction): string
    {
        $payment = $this->mercadoPago->getPayment((string) $transaction->gateway_reference);
        $status = (string) data_get($payment, 'status', '');

        if ($payment === null || $status === '') {
            return self::CHECK_UNAVAILABLE;
        }

        if ($transaction->raffle_id !== null && (string) data_get($payment, 'external_reference') !== (string) $transaction->raffle_id) {
            return self::CHECK_MISMATCH;
        }

        $raffle = $transaction->raffle;
        $before = ['status' => $transaction->status, 'raffle_status' => $raffle?->status];

        return DB::transaction(function () use ($transaction, $payment, $status, $raffle, $before) {
            $summary = array_intersect_key($payment, array_flip(self::PAYMENT_FIELDS));
            $paid = data_get($payment, 'transaction_details.total_paid_amount');
            if (is_numeric($paid)) {
                $summary['total_paid_amount'] = (float) $paid;
            }
            $summary['checked_at'] = now()->toIso8601String();

            $payload = json_decode((string) $transaction->payload, true) ?: [];
            $transaction->forceFill([
                'status' => $status,
                'payload' => json_encode(array_merge($payload, $summary), JSON_UNESCAPED_UNICODE),
            ])->save();

            $awaiting = $status === 'approved' && $raffle !== null && $raffle->status === Raffle::STATUS_AWAITING_PAYMENT;
            $released = $awaiting && ! $raffle->isSuspended();
            if ($released) {
                $raffle->update(['status' => Raffle::STATUS_ACTIVE]);
            }

            PlatformAudit::record('transaction.checked', $transaction, [
                'before' => $before,
                'after' => array_filter([
                    'status' => $status,
                    'raffle_status' => $raffle?->status,
                    'released' => $released,
                    'kept_suspended' => $awaiting && ! $released,
                ], fn ($value) => $value !== false && $value !== null),
            ]);

            return match (true) {
                $released => self::CHECK_RELEASED,
                $awaiting => self::CHECK_APPROVED_SUSPENDED,
                $before['status'] !== $status => self::CHECK_UPDATED,
                default => self::CHECK_UNCHANGED,
            };
        });
    }

    /** Marca a tarifa aprovada como estornada (devolvida por fora do sistema). A rifa não muda: suspenda em Rifas se precisar. */
    public function refund(Transaction $transaction, string $reason): void
    {
        $before = ['status' => $transaction->status];
        $admin = auth('platform')->user();
        $payload = json_decode((string) $transaction->payload, true) ?: [];
        $payload['refunded_manually'] = [
            'reason' => $reason,
            'platform_admin_id' => $admin?->getKey(),
            'at' => now()->toIso8601String(),
        ];

        DB::transaction(function () use ($transaction, $payload, $before, $reason) {
            $transaction->forceFill(['status' => 'refunded', 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)])->save();

            PlatformAudit::record('transaction.refunded_manually', $transaction, [
                'before' => $before,
                'after' => ['status' => 'refunded', 'reason' => $reason],
            ]);
        });
    }
}
