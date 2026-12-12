<?php

namespace App\Services\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\AdminPaymentHistory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Números do painel da gestão: KPIs do período (7/30/90 dias) com variação contra o período anterior de mesmo tamanho,
 * receita diária de tarifas, alertas e listas curtas.
 *
 * Regras:
 *  - Período = os N últimos dias inteiros, contando hoje; o anterior = os N dias antes dele.
 *  - Receita = tarifas de liberação aprovadas (transactions.status = approved), pela data da transação, na moeda da tarifa.
 *  - Liberadas = rifas distintas com tarifa aprovada no período.
 *  - Finalizadas = rifas com status finalizada atualizadas no período (não há coluna com a data do encerramento).
 *  - Volume dos donos = pagamentos de números aprovados (pela data do pagamento), por moeda da rifa.
 *  - Dono = cliente com pelo menos uma rifa (colaboradores que só compram números não entram).
 */
final class PlatformDashboard
{
    /** @var list<int> */
    public const PERIODS = [7, 30, 90];

    public const DEFAULT_PERIOD = 30;

    /** Rifas aguardando a tarifa há mais de N dias viram alerta. */
    public const STALE_AWAITING_DAYS = 3;

    /** Checkout Pro em análise no gateway há mais de N dias vira alerta. */
    public const STALE_REVIEW_DAYS = 7;

    /** Itens das listas "Últimas rifas liberadas" e "Últimos donos". */
    public const LATEST_LIMIT = 5;

    /** Período válido a partir de ?period= (qualquer outro valor cai no padrão). */
    public static function period(mixed $value): int
    {
        $days = filter_var($value, FILTER_VALIDATE_INT);

        return in_array($days, self::PERIODS, true) ? $days : self::DEFAULT_PERIOD;
    }

    /** Variação percentual inteira; null quando o período anterior é zero (não há base de comparação). */
    public static function change(float $current, float $previous): ?int
    {
        if (abs($previous) < 0.00001) {
            return null;
        }

        return (int) round(($current - $previous) * 100 / $previous);
    }

    /**
     * @return array{
     *     period: int,
     *     start: Carbon,
     *     end: Carbon,
     *     revenue: array{current: float, previous: float, change: int|null, currency: string, daily: list<array{date: Carbon, amount: float}>},
     *     volume: array{current: array<string, float>, previous: array<string, float>},
     *     raffles: array{created: array{current: int, previous: int, change: int|null}, released: array{current: int, previous: int, change: int|null}, finished: array{current: int, previous: int, change: int|null}, stale_awaiting: int},
     *     owners: array{total: int, connected: int, connected_percent: int, token_errors: int, new: array{current: int, previous: int, change: int|null}},
     *     alerts: array{payment_issues: int, token_errors: int, stale_reviews: int, stale_awaiting: int},
     *     latest_releases: list<array{transaction: Transaction, raffle: Raffle|null, owner: Customer|null, amount: float}>,
     *     latest_owners: Collection<int, Customer>
     * }
     */
    public function summary(int $period, ?Carbon $now = null): array
    {
        $period = self::period($period);
        $end = ($now ?? Carbon::now())->copy();
        $start = $end->copy()->startOfDay()->subDays($period - 1);
        $previousStart = $start->copy()->subDays($period);

        $releases = $this->releases($start, $previousStart, $end, $period);
        $raffles = $this->raffles($start, $previousStart, $end);
        $raffles['released'] = $releases['released'];
        $owners = $this->owners($start, $previousStart, $end);

        return [
            'period' => $period,
            'start' => $start,
            'end' => $end,
            'revenue' => $releases['revenue'],
            'volume' => $this->volume($start, $previousStart, $end),
            'raffles' => $raffles,
            'owners' => $owners,
            'alerts' => [
                'payment_issues' => NumberPayment::query()->withIssue()->count(),
                'token_errors' => $owners['token_errors'],
                'stale_reviews' => NumberPayment::query()
                    ->pending()
                    ->inReview()
                    ->where('created_at', '<', $end->copy()->subDays(self::STALE_REVIEW_DAYS))
                    ->count(),
                'stale_awaiting' => $raffles['stale_awaiting'],
            ],
            'latest_releases' => $this->latestReleases(),
            'latest_owners' => $this->latestOwners(),
        ];
    }

    /**
     * Receita de tarifas (total, anterior e por dia) e rifas liberadas, numa única consulta de transações aprovadas.
     *
     * @return array{revenue: array{current: float, previous: float, change: int|null, currency: string, daily: list<array{date: Carbon, amount: float}>}, released: array{current: int, previous: int, change: int|null}}
     */
    private function releases(Carbon $start, Carbon $previousStart, Carbon $end, int $period): array
    {
        $transactions = Transaction::query()
            ->with('raffle:id,total_numbers,number_price,currency')
            ->where('status', 'approved')
            ->where('created_at', '>=', $previousStart)
            ->where('created_at', '<=', $end)
            ->get(['id', 'raffle_id', 'status', 'payload', 'created_at']);

        $daily = [];
        for ($day = 0; $day < $period; $day++) {
            $date = $start->copy()->addDays($day);
            $daily[$date->toDateString()] = ['date' => $date, 'amount' => 0.0];
        }

        $current = $previous = 0.0;
        $releasedNow = $releasedBefore = [];

        foreach ($transactions as $transaction) {
            $amount = AdminPaymentHistory::amount($transaction);

            if ($transaction->created_at->gte($start)) {
                $current += $amount;
                $releasedNow[(int) $transaction->raffle_id] = true;
                $key = $transaction->created_at->toDateString();
                if (isset($daily[$key])) {
                    $daily[$key]['amount'] += $amount;
                }
            } else {
                $previous += $amount;
                $releasedBefore[(int) $transaction->raffle_id] = true;
            }
        }

        return [
            'revenue' => [
                'current' => round($current, 2),
                'previous' => round($previous, 2),
                'change' => self::change($current, $previous),
                'currency' => PlatformSetting::FEE_CURRENCY,
                'daily' => array_map(fn (array $day) => ['date' => $day['date'], 'amount' => round($day['amount'], 2)], array_values($daily)),
            ],
            'released' => self::comparison(count($releasedNow), count($releasedBefore)),
        ];
    }

    /**
     * @return array{current: array<string, float>, previous: array<string, float>}
     */
    private function volume(Carbon $start, Carbon $previousStart, Carbon $end): array
    {
        $rows = NumberPayment::query()
            ->toBase()
            ->join('raffles', 'raffles.id', '=', 'number_payments.raffle_id')
            ->where('number_payments.status', NumberPayment::STATUS_APPROVED)
            ->where('number_payments.paid_at', '>=', $previousStart)
            ->where('number_payments.paid_at', '<=', $end)
            ->groupBy('raffles.currency')
            ->select('raffles.currency')
            ->selectRaw('SUM(CASE WHEN number_payments.paid_at >= ? THEN number_payments.amount ELSE 0 END) AS current_amount', [$start])
            ->selectRaw('SUM(CASE WHEN number_payments.paid_at < ? THEN number_payments.amount ELSE 0 END) AS previous_amount', [$start])
            ->get();

        $volume = ['current' => [], 'previous' => []];
        foreach ($rows as $row) {
            $currency = strtoupper((string) ($row->currency ?: config('rifa.default_currency', 'BRL')));
            foreach (['current', 'previous'] as $key) {
                $amount = (float) $row->{$key.'_amount'};
                if ($amount > 0) {
                    $volume[$key][$currency] = round(($volume[$key][$currency] ?? 0) + $amount, 2);
                }
            }
        }

        ksort($volume['current']);
        ksort($volume['previous']);

        return $volume;
    }

    /**
     * @return array{created: array{current: int, previous: int, change: int|null}, finished: array{current: int, previous: int, change: int|null}, stale_awaiting: int}
     */
    private function raffles(Carbon $start, Carbon $previousStart, Carbon $end): array
    {
        $row = Raffle::query()
            ->toBase()
            ->selectRaw('SUM(CASE WHEN created_at >= ? AND created_at <= ? THEN 1 ELSE 0 END) AS created_current', [$start, $end])
            ->selectRaw('SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) AS created_previous', [$previousStart, $start])
            ->selectRaw('SUM(CASE WHEN status = ? AND updated_at >= ? AND updated_at <= ? THEN 1 ELSE 0 END) AS finished_current', [Raffle::STATUS_FINISHED, $start, $end])
            ->selectRaw('SUM(CASE WHEN status = ? AND updated_at >= ? AND updated_at < ? THEN 1 ELSE 0 END) AS finished_previous', [Raffle::STATUS_FINISHED, $previousStart, $start])
            ->selectRaw('SUM(CASE WHEN status = ? AND created_at < ? THEN 1 ELSE 0 END) AS stale_awaiting', [Raffle::STATUS_AWAITING_PAYMENT, $end->copy()->subDays(self::STALE_AWAITING_DAYS)])
            ->first();

        return [
            'created' => self::comparison((int) $row?->created_current, (int) $row?->created_previous),
            'finished' => self::comparison((int) $row?->finished_current, (int) $row?->finished_previous),
            'stale_awaiting' => (int) $row?->stale_awaiting,
        ];
    }

    /**
     * @return array{total: int, connected: int, connected_percent: int, token_errors: int, new: array{current: int, previous: int, change: int|null}}
     */
    private function owners(Carbon $start, Carbon $previousStart, Carbon $end): array
    {
        $row = Customer::query()
            ->whereHas('raffles')
            ->toBase()
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN '.Customer::MERCADO_PAGO_OAUTH_SQL.' THEN 1 ELSE 0 END) AS connected')
            ->selectRaw('SUM(CASE WHEN '.Customer::MERCADO_PAGO_TOKEN_ERROR_SQL.' IS NOT NULL THEN 1 ELSE 0 END) AS token_errors')
            ->selectRaw('SUM(CASE WHEN created_at >= ? AND created_at <= ? THEN 1 ELSE 0 END) AS new_current', [$start, $end])
            ->selectRaw('SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) AS new_previous', [$previousStart, $start])
            ->first();

        $total = (int) $row?->total;
        $connected = (int) $row?->connected;

        return [
            'total' => $total,
            'connected' => $connected,
            'connected_percent' => $total > 0 ? (int) round($connected * 100 / $total) : 0,
            'token_errors' => (int) $row?->token_errors,
            'new' => self::comparison((int) $row?->new_current, (int) $row?->new_previous),
        ];
    }

    /**
     * @return list<array{transaction: Transaction, raffle: Raffle|null, owner: Customer|null, amount: float}>
     */
    private function latestReleases(): array
    {
        return Transaction::query()
            ->with(['raffle:id,customer_id,title,total_numbers,number_price,currency', 'raffle.customer:id,name'])
            ->where('status', 'approved')
            ->latest()
            ->latest('id')
            ->limit(self::LATEST_LIMIT)
            ->get(['id', 'raffle_id', 'status', 'payload', 'created_at'])
            ->map(fn (Transaction $transaction) => [
                'transaction' => $transaction,
                'raffle' => $transaction->raffle,
                'owner' => $transaction->raffle?->customer,
                'amount' => AdminPaymentHistory::amount($transaction),
            ])
            ->all();
    }

    /**
     * Donos mais recentes. O token do Mercado Pago não é carregado: só a flag mp_connected (0/1).
     *
     * @return Collection<int, Customer>
     */
    private function latestOwners(): Collection
    {
        return Customer::query()
            ->whereHas('raffles')
            ->select(['id', 'name', 'email', 'phone', 'created_at'])
            ->selectRaw(Customer::MERCADO_PAGO_TOKEN_ERROR_SQL.' AS mp_error_at')
            ->selectRaw('CASE WHEN '.Customer::MERCADO_PAGO_OAUTH_SQL.' THEN 1 ELSE 0 END AS mp_connected')
            ->withCount('raffles')
            ->latest()
            ->latest('id')
            ->limit(self::LATEST_LIMIT)
            ->get();
    }

    /** @return array{current: int, previous: int, change: int|null} */
    private static function comparison(int $current, int $previous): array
    {
        return ['current' => $current, 'previous' => $previous, 'change' => self::change($current, $previous)];
    }
}
