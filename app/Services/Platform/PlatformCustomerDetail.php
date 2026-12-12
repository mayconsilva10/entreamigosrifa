<?php

namespace App\Services\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformAuditLog;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\AdminPaymentHistory;
use Illuminate\Support\Collection;

/**
 * Detalhe do dono na gestão: dados completos (sem tokens do Mercado Pago), rifas, últimos pagamentos de números recebidos,
 * tarifas pagas e a linha do tempo da auditoria sobre ele. Dinheiro e auditoria só são consultados quando o papel pode ver.
 */
class PlatformCustomerDetail
{
    public const RAFFLES_LIMIT = 10;

    public const PAYMENTS_LIMIT = 10;

    public const FEES_LIMIT = 10;

    public const AUDIT_LIMIT = 20;

    /**
     * @return array{
     *     raffles: Collection<int, Raffle>,
     *     raffle_counts: array{total: int, active: int},
     *     volume: float|null,
     *     payments: Collection<int, NumberPayment>|null,
     *     fees: list<array{transaction: Transaction, amount: float}>|null,
     *     fees_total: float|null,
     *     audit: Collection<int, PlatformAuditLog>|null
     * }
     */
    public function load(Customer $customer, bool $withPayments, bool $withFees, bool $withAudit): array
    {
        $raffleCounts = $customer->raffles()->toBase()
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN status = '.Raffle::STATUS_ACTIVE.' THEN 1 ELSE 0 END) AS active')
            ->first();

        $raffles = $customer->raffles()
            ->withNumberCounts()
            ->latest()
            ->latest('id')
            ->limit(self::RAFFLES_LIMIT)
            ->get(['id', 'customer_id', 'title', 'status', 'total_numbers', 'number_price', 'currency', 'winners', 'suspended_at', 'created_at']);

        return [
            'raffles' => $raffles,
            'raffle_counts' => ['total' => (int) ($raffleCounts->total ?? 0), 'active' => (int) ($raffleCounts->active ?? 0)],
            'volume' => $withPayments
                ? round((float) $customer->receivedNumberPayments()->where('number_payments.status', NumberPayment::STATUS_APPROVED)->sum('number_payments.amount'), 2)
                : null,
            'payments' => $withPayments ? $this->payments($customer) : null,
            ...$this->fees($customer, $withFees),
            'audit' => $withAudit
                ? PlatformAuditLog::query()
                    ->with('admin:id,name,email')
                    ->where('subject_type', $customer->getMorphClass())
                    ->where('subject_id', $customer->getKey())
                    ->latest('created_at')
                    ->latest('id')
                    ->limit(self::AUDIT_LIMIT)
                    ->get()
                : null,
        ];
    }

    /** @return Collection<int, NumberPayment> */
    private function payments(Customer $customer): Collection
    {
        return $customer->receivedNumberPayments()
            ->with(['raffle:id,title,currency', 'customer:id,name'])
            ->latest('number_payments.created_at')
            ->latest('number_payments.id')
            ->limit(self::PAYMENTS_LIMIT)
            ->get(['number_payments.id', 'number_payments.raffle_id', 'number_payments.customer_id', 'number_payments.method',
                'number_payments.status', 'number_payments.amount', 'number_payments.issue', 'number_payments.created_at']);
    }

    /**
     * Tarifas de liberação aprovadas (total + últimas).
     *
     * @return array{fees: list<array{transaction: Transaction, amount: float}>|null, fees_total: float|null}
     */
    private function fees(Customer $customer, bool $withFees): array
    {
        if (! $withFees) {
            return ['fees' => null, 'fees_total' => null];
        }

        $transactions = $customer->releaseTransactions()
            ->with('raffle:id,title,total_numbers,number_price,currency')
            ->where('transactions.status', 'approved')
            ->latest('transactions.created_at')
            ->latest('transactions.id')
            ->get(['transactions.id', 'transactions.raffle_id', 'transactions.status', 'transactions.payload', 'transactions.created_at']);

        $fees = $transactions->map(fn (Transaction $transaction) => [
            'transaction' => $transaction,
            'amount' => AdminPaymentHistory::amount($transaction),
        ]);

        return [
            'fees' => $fees->take(self::FEES_LIMIT)->values()->all(),
            'fees_total' => round((float) $fees->sum('amount'), 2),
        ];
    }
}
