<?php

namespace App\Services\Platform;

use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Gateways\GatewayPayment;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\Platform\MercadoPagoPlatformGateway;
use App\Services\Gateways\Platform\PlatformGateway;
use App\Services\PlatformAudit;
use App\Services\RaffleRelease;
use App\Services\ReleaseFee;
use Illuminate\Support\Facades\DB;

/**
 * Ações do financeiro sobre uma tarifa de liberação, auditadas com antes/depois. A conferência e o estorno usam o gateway
 * em que a tarifa foi cobrada (transactions.gateway, com a conta salva na gestão; o Mercado Pago sem conta salva usa o
 * .env), não o gateway ativo. Tarifas manuais só podem ser marcadas como estornadas.
 */
class PlatformFinanceActions
{
    /** O gateway da tarifa não tem conta conectada (ex.: desconectado na gestão). Vale para check e refund. */
    public const NOT_CONNECTED = 'not_connected';

    public const CHECK_UNAVAILABLE = 'unavailable';

    public const CHECK_NOT_FOUND = 'not_found';

    public const CHECK_MISMATCH = 'mismatch';

    public const CHECK_RELEASED = 'released';

    public const CHECK_APPROVED_SUSPENDED = 'approved_suspended';

    public const CHECK_APPROVED_NOT_COVERING = 'approved_not_covering';

    public const CHECK_UPDATED = 'updated';

    public const CHECK_UNCHANGED = 'unchanged';

    public const REFUND_DONE = 'refunded';

    public const REFUND_ALREADY = 'already_refunded';

    public const REFUND_MARKED = 'marked';

    public const REFUND_UNAVAILABLE = 'unavailable';

    public const REFUND_NOT_FOUND = 'not_found';

    public const REFUND_MISMATCH = 'mismatch';

    public const REFUND_NOT_APPROVED = 'not_approved';

    public const REFUND_REJECTED = 'rejected';

    /** Campos do pagamento do Mercado Pago guardados no payload depois da conferência (nunca o JSON inteiro da API). */
    private const PAYMENT_FIELDS = ['status', 'status_detail', 'payment_method_id', 'payment_type_id', 'transaction_amount', 'currency_id', 'date_created', 'date_approved'];

    /** billingType do Asaas => método exibido no financeiro (platform.finance.methods.*). */
    private const BILLING_TYPES = ['PIX' => 'pix', 'CREDIT_CARD' => 'credit_card', 'DEBIT_CARD' => 'debit_card', 'BOLETO' => 'ticket'];

    public function __construct(private PlatformFinance $finance, private RaffleRelease $release) {}

    /** Gateway em que a tarifa foi cobrada, com a conta salva dele; null = manual, fora do registro ou sem id no gateway. */
    public function gatewayFor(Transaction $transaction): ?PlatformGateway
    {
        return (string) $transaction->gateway_reference !== '' ? $this->finance->gatewayFor($transaction) : null;
    }

    /**
     * Consulta o pagamento no gateway da tarifa e atualiza a situação. Aprovado, da rifa (referência "rl:{id}"; no Mercado
     * Pago também o id puro), cobrindo a taxa e com a rifa aguardando: libera como o webhook (RaffleRelease::approve),
     * exceto se a rifa estiver suspensa (a transação fica aprovada e a suspensão é mantida, sem liberar).
     */
    public function check(Transaction $transaction): string
    {
        $gateway = $this->gatewayFor($transaction);

        if ($gateway === null) {
            return self::CHECK_UNAVAILABLE;
        }

        if (! $gateway->isConfigured()) {
            return self::NOT_CONNECTED;
        }

        $payment = $gateway->fetchPayment((string) $transaction->gateway_reference);

        if ($payment === null) {
            return $gateway->lastCallFailed() ? self::CHECK_UNAVAILABLE : self::CHECK_NOT_FOUND;
        }

        if (! $this->belongsToRaffle($transaction, $payment, $gateway)) {
            return self::CHECK_MISMATCH;
        }

        $raffle = $transaction->raffle;
        $before = ['status' => $transaction->status, 'raffle_status' => $raffle?->status];
        $status = self::storedStatus($payment, $gateway);

        return DB::transaction(function () use ($transaction, $payment, $gateway, $status, $raffle, $before) {
            $payload = json_decode((string) $transaction->payload, true) ?: [];
            $transaction->forceFill([
                'status' => $status,
                'gateway_status' => $payment->status->value,
                'payload' => json_encode(array_merge($payload, self::summary($payment)), JSON_UNESCAPED_UNICODE),
            ])->save();

            $awaiting = $payment->isApproved() && $raffle !== null && $raffle->status === Raffle::STATUS_AWAITING_PAYMENT;
            $suspended = $awaiting && $raffle->isSuspended();
            $covers = $awaiting && ReleaseFee::isPaidBy($raffle, $payment, self::acceptsLegacyReference($gateway));
            $released = $awaiting && ! $suspended && $covers && $this->release->approve($raffle, $payment, $gateway);

            PlatformAudit::record('transaction.checked', $transaction, [
                'before' => $before,
                'after' => array_filter([
                    'gateway' => $gateway->key(),
                    'status' => $status,
                    'raffle_status' => $raffle?->status,
                    'released' => $released,
                    'kept_suspended' => $suspended,
                    'not_covering' => $awaiting && ! $suspended && ! $covers,
                ], fn ($value) => $value !== false && $value !== null),
            ]);

            return match (true) {
                $released => self::CHECK_RELEASED,
                $suspended => self::CHECK_APPROVED_SUSPENDED,
                $awaiting && ! $covers => self::CHECK_APPROVED_NOT_COVERING,
                $before['status'] !== $status => self::CHECK_UPDATED,
                default => self::CHECK_UNCHANGED,
            };
        });
    }

    /**
     * Estorna a tarifa aprovada. Cobrada num gateway: pede o estorno total na API (conta da tarifa) depois de conferir que o
     * pagamento é desta rifa e ainda está aprovado; já estornado na API só é registrado (nunca estorna duas vezes).
     * Manual: só marca como estornada (valor devolvido fora do sistema). A rifa não muda: suspenda em Rifas se precisar.
     */
    public function refund(Transaction $transaction, string $reason): string
    {
        if ($transaction->gatewayKey() === null) {
            $this->markRefunded($transaction, $reason, 'transaction.refunded_manually', 'refunded_manually', null);

            return self::REFUND_MARKED;
        }

        $gateway = $this->gatewayFor($transaction);

        if ($gateway === null) {
            return self::REFUND_UNAVAILABLE;
        }

        if (! $gateway->isConfigured()) {
            return self::NOT_CONNECTED;
        }

        $reference = (string) $transaction->gateway_reference;
        $payment = $gateway->fetchPayment($reference);

        if ($payment === null) {
            return $gateway->lastCallFailed() ? self::REFUND_UNAVAILABLE : self::REFUND_NOT_FOUND;
        }

        if (! $this->belongsToRaffle($transaction, $payment, $gateway)) {
            return self::REFUND_MISMATCH;
        }

        if ($payment->status->reversesApproval()) {
            $this->markRefunded($transaction, $reason, 'transaction.refunded', 'refund', $payment, $gateway, alreadyRefunded: true);

            return self::REFUND_ALREADY;
        }

        if (! $payment->isApproved()) {
            return self::REFUND_NOT_APPROVED;
        }

        $refunded = $gateway->refund($reference);

        if ($refunded === null || ! $refunded->status->reversesApproval()) {
            return $refunded === null && $gateway->lastCallFailed() ? self::REFUND_UNAVAILABLE : self::REFUND_REJECTED;
        }

        $this->markRefunded($transaction, $reason, 'transaction.refunded', 'refund', $refunded, $gateway);

        return self::REFUND_DONE;
    }

    /** A referência do pagamento é a da rifa da tarifa ("rl:{id}"; no Mercado Pago também o id puro); sem rifa, aceita. */
    private function belongsToRaffle(Transaction $transaction, GatewayPayment $payment, PlatformGateway $gateway): bool
    {
        if ($transaction->raffle_id === null) {
            return true;
        }

        return ReleaseFee::raffleIdFromReference($payment->externalReference, self::acceptsLegacyReference($gateway)) === (int) $transaction->raffle_id;
    }

    /** Grava a tarifa como estornada e audita; $payment = como ficou na API (null no estorno manual). */
    private function markRefunded(Transaction $transaction, string $reason, string $action, string $payloadKey, ?GatewayPayment $payment, ?PlatformGateway $gateway = null, bool $alreadyRefunded = false): void
    {
        $before = ['status' => $transaction->status];
        $status = $payment !== null && $gateway !== null ? self::storedStatus($payment, $gateway) : 'refunded';
        $admin = auth('platform')->user();

        $payload = json_decode((string) $transaction->payload, true) ?: [];
        if ($payment !== null) {
            $payload = array_merge($payload, self::summary($payment));
        }
        $payload[$payloadKey] = array_filter([
            'reason' => $reason,
            'platform_admin_id' => $admin?->getKey(),
            'already_refunded' => $alreadyRefunded ?: null,
            'at' => now()->toIso8601String(),
        ], fn ($value) => $value !== null);

        DB::transaction(function () use ($transaction, $payload, $before, $reason, $action, $status, $payment, $gateway, $alreadyRefunded) {
            $transaction->forceFill([
                'status' => $status,
                'gateway_status' => $payment?->status->value ?? GatewayPaymentStatus::Refunded->value,
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ])->save();

            PlatformAudit::record($action, $transaction, [
                'before' => $before,
                'after' => array_filter([
                    'gateway' => $gateway?->key(),
                    'status' => $status,
                    'already_refunded' => $alreadyRefunded ?: null,
                    'reason' => $reason,
                ], fn ($value) => $value !== null),
            ]);
        });
    }

    /**
     * Valor de transactions.status: o cru no Mercado Pago (como sempre foi gravado); nos demais, o status comum
     * ("approved", "pending", "refunded"...), que o financeiro agrupa igual (PlatformFinance::group).
     */
    private static function storedStatus(GatewayPayment $payment, PlatformGateway $gateway): string
    {
        return $gateway->key() === MercadoPagoPlatformGateway::KEY && $payment->rawStatus !== ''
            ? $payment->rawStatus
            : $payment->status->value;
    }

    /** O Mercado Pago ainda tem cobranças antigas com o id puro da rifa na referência. */
    private static function acceptsLegacyReference(PlatformGateway $gateway): bool
    {
        return $gateway->key() === MercadoPagoPlatformGateway::KEY;
    }

    /**
     * Resumo do pagamento para o payload (lido pelo detalhe do financeiro), sem dados do pagador.
     *
     * @return array<string, mixed>
     */
    private static function summary(GatewayPayment $payment): array
    {
        $raw = $payment->raw;
        $summary = array_intersect_key($raw, array_flip(self::PAYMENT_FIELDS));

        $summary['status'] = $payment->rawStatus;
        $summary['status_detail'] ??= $payment->statusDetail;
        $summary['transaction_amount'] ??= $payment->amount;
        $summary['currency_id'] ??= $payment->currency;

        $billingType = (string) data_get($raw, 'billingType', '');
        if (! isset($summary['payment_method_id']) && $billingType !== '') {
            $summary['payment_method_id'] = self::BILLING_TYPES[$billingType] ?? strtolower($billingType);
        }

        $approvedAt = data_get($raw, 'confirmedDate') ?? data_get($raw, 'paymentDate');
        if (! isset($summary['date_approved']) && is_string($approvedAt) && $approvedAt !== '') {
            $summary['date_approved'] = $approvedAt;
        }

        $paid = data_get($raw, 'transaction_details.total_paid_amount');
        $summary['total_paid_amount'] = is_numeric($paid) ? (float) $paid : $payment->amount;

        $net = data_get($raw, 'transaction_details.net_received_amount') ?? data_get($raw, 'netValue');
        if (is_numeric($net)) {
            $summary['net_received_amount'] = (float) $net;
        }

        $summary['checked_at'] = now()->toIso8601String();

        return array_filter($summary, fn ($value) => $value !== null);
    }
}
