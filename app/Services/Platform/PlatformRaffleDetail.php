<?php

namespace App\Services\Platform;

use App\Models\NumberPayment;
use App\Models\PlatformAuditLog;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\AdminPaymentHistory;
use App\Services\RaffleNumbers;
use Illuminate\Support\Collection;

/**
 * Detalhe da rifa na gestão: contadores, mapa resumido dos números (faixas), pagamentos de números, tarifas de liberação,
 * ganhadores, auditoria e a regra de exclusão. Dinheiro e auditoria só são consultados quando o papel pode ver.
 */
class PlatformRaffleDetail
{
    /** Máximo de faixas do mapa resumido (rifas grandes agrupam vários números por faixa). */
    public const MAP_SEGMENTS = 100;

    public const PAYMENTS_LIMIT = 15;

    public const AUDIT_LIMIT = 20;

    public function __construct(private RaffleNumbers $raffleNumbers) {}

    /**
     * @return array{
     *     counts: array{paid: int, reserved: int, free: int, total: int},
     *     map: list<array{from: int, to: int, paid: int, reserved: int, free: int}>,
     *     payments: Collection<int, NumberPayment>|null,
     *     payment_counts: array{approved: int, pending: int, issues: int}|null,
     *     fees: list<array{transaction: Transaction, amount: float}>|null,
     *     audit: Collection<int, PlatformAuditLog>|null,
     *     deletion_blocker: string|null
     * }
     */
    public function load(Raffle $raffle, bool $withPayments, bool $withFees, bool $withAudit): array
    {
        $counts = $raffle->numberCounts();
        $total = max(0, (int) $raffle->total_numbers);

        return [
            'counts' => $counts + ['free' => max(0, $total - $counts['paid'] - $counts['reserved']), 'total' => $total],
            'map' => $this->map($raffle),
            'payments' => $withPayments ? $this->payments($raffle) : null,
            'payment_counts' => $withPayments ? $this->paymentCounts($raffle) : null,
            'fees' => $withFees ? $this->fees($raffle) : null,
            'audit' => $withAudit
                ? PlatformAuditLog::query()
                    ->with('admin:id,name,email')
                    ->where('subject_type', $raffle->getMorphClass())
                    ->where('subject_id', $raffle->getKey())
                    ->latest('created_at')
                    ->latest('id')
                    ->limit(self::AUDIT_LIMIT)
                    ->get()
                : null,
            'deletion_blocker' => $this->deletionBlocker($raffle),
        ];
    }

    /**
     * Por que a rifa não pode ser excluída (chave em platform.raffles.delete.blocked.*), ou null quando pode.
     * Nunca apaga dinheiro recebido: pagamento aprovado/estornado, Pix/checkout em andamento ou número pago bloqueiam.
     */
    public function deletionBlocker(Raffle $raffle): ?string
    {
        return match (true) {
            $raffle->numberPayments()->whereIn('status', [NumberPayment::STATUS_APPROVED, NumberPayment::STATUS_REFUNDED])->exists() => 'approved_payments',
            $this->raffleNumbers->hasLivePayments($raffle) => 'live_payments',
            $raffle->takenNumbers()->where('situation', Raffle::UNAVAILABLE)->exists() => 'paid_numbers',
            default => null,
        };
    }

    /**
     * Mapa resumido: até MAP_SEGMENTS faixas consecutivas com quantos números pagos/reservados/livres em cada uma.
     *
     * @return list<array{from: int, to: int, paid: int, reserved: int, free: int}>
     */
    public function map(Raffle $raffle): array
    {
        $total = max(0, (int) $raffle->total_numbers);
        if ($total === 0) {
            return [];
        }

        $size = (int) ceil($total / self::MAP_SEGMENTS);
        $rows = $raffle->takenNumbers()->toBase()->where('number', '<=', $total)->get(['number', 'situation']);

        $segments = [];
        for ($from = 1; $from <= $total; $from += $size) {
            $segments[] = ['from' => $from, 'to' => min($total, $from + $size - 1), 'paid' => 0, 'reserved' => 0, 'free' => 0];
        }

        foreach ($rows as $row) {
            $index = intdiv((int) $row->number - 1, $size);
            if (! isset($segments[$index])) {
                continue;
            }
            $segments[$index][$row->situation === Raffle::UNAVAILABLE ? 'paid' : 'reserved']++;
        }

        foreach ($segments as &$segment) {
            $segment['free'] = $segment['to'] - $segment['from'] + 1 - $segment['paid'] - $segment['reserved'];
        }

        return $segments;
    }

    /** @return Collection<int, NumberPayment> */
    private function payments(Raffle $raffle): Collection
    {
        return $raffle->numberPayments()
            ->with('customer:id,name')
            ->latest()
            ->latest('id')
            ->limit(self::PAYMENTS_LIMIT)
            ->get(['id', 'raffle_id', 'customer_id', 'method', 'status', 'amount', 'issue', 'numbers', 'created_at']);
    }

    /** @return array{approved: int, pending: int, issues: int} */
    private function paymentCounts(Raffle $raffle): array
    {
        $row = $raffle->numberPayments()->toBase()
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS approved', [NumberPayment::STATUS_APPROVED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS pending', [NumberPayment::STATUS_PENDING])
            ->selectRaw('SUM(CASE WHEN issue IS NOT NULL AND issue_resolved_at IS NULL THEN 1 ELSE 0 END) AS issues')
            ->first();

        return [
            'approved' => (int) ($row->approved ?? 0),
            'pending' => (int) ($row->pending ?? 0),
            'issues' => (int) ($row->issues ?? 0),
        ];
    }

    /**
     * Tarifas de liberação da rifa (todas as transações, inclusive manuais).
     *
     * @return list<array{transaction: Transaction, amount: float}>
     */
    private function fees(Raffle $raffle): array
    {
        return $raffle->transactions()
            ->latest()
            ->latest('id')
            ->get()
            ->each(fn (Transaction $transaction) => $transaction->setRelation('raffle', $raffle))
            ->map(fn (Transaction $transaction) => ['transaction' => $transaction, 'amount' => AdminPaymentHistory::amount($transaction)])
            ->values()
            ->all();
    }
}
