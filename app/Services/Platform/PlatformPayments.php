<?php

namespace App\Services\Platform;

use App\Models\NumberPayment;
use App\Services\Gateways\PaymentGateways;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Pagamentos de números de todos os donos (dinheiro na conta do dono, não da plataforma).
 * Filtros: status=pending|approved|review|issue|refunded|expired, method=pix|checkout_pro, gateway (registro),
 * owner (id do dono), raffle (id da rifa), from/to (Y-m-d, criação), days (com status=review: em análise há mais de N dias),
 * q (comprador, rifa, dono, id no gateway, id do pagamento ou da rifa), page.
 * Aliases dos alertas do painel: ?issue=open = status=issue; ?review=stale&days=N = status=review&days=N.
 * "issue" é a fila "Precisa de atenção": ocorrências em aberto, da mais antiga para a mais recente.
 */
class PlatformPayments
{
    public const PER_PAGE = 25;

    /** Ordem dos chips de situação (all = sem filtro). */
    public const CHIPS = ['all', 'pending', 'approved', 'review', 'issue', 'refunded', 'expired'];

    public const METHODS = [NumberPayment::METHOD_PIX, NumberPayment::METHOD_CHECKOUT_PRO];

    /** Chips que são um status local de number_payments. */
    private const STATUS_CHIPS = [
        'pending' => NumberPayment::STATUS_PENDING,
        'approved' => NumberPayment::STATUS_APPROVED,
        'refunded' => NumberPayment::STATUS_REFUNDED,
        'expired' => NumberPayment::STATUS_EXPIRED,
    ];

    private const MAX_DAYS = 365;

    public function __construct(private PaymentGateways $gateways) {}

    /** @return list<string> chaves do registro de gateways */
    public function gatewayKeys(): array
    {
        return array_keys($this->gateways->all());
    }

    /**
     * Filtros normalizados da query string.
     *
     * @param  array<string, mixed>  $query
     * @return array{q: string, status: string, method: string, gateway: string, owner: string, raffle: string, from: string, to: string, days: string}
     */
    public function filters(array $query): array
    {
        $status = (string) ($query['status'] ?? '');
        $days = self::positive($query['days'] ?? null, self::MAX_DAYS);

        if ($status === '' && ($query['issue'] ?? null) === 'open') {
            $status = 'issue';
        }

        if ($status === '' && ($query['review'] ?? null) === 'stale') {
            $status = 'review';
            $days = $days !== '' ? $days : (string) PlatformDashboard::STALE_REVIEW_DAYS;
        }

        $status = in_array($status, array_slice(self::CHIPS, 1), true) ? $status : '';

        $from = self::date($query['from'] ?? null);
        $to = self::date($query['to'] ?? null);
        if ($from !== '' && $to !== '' && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [
            'q' => mb_substr(trim((string) ($query['q'] ?? '')), 0, 100),
            'status' => $status,
            'method' => in_array($query['method'] ?? '', self::METHODS, true) ? (string) $query['method'] : '',
            'gateway' => in_array($query['gateway'] ?? '', $this->gatewayKeys(), true) ? (string) $query['gateway'] : '',
            'owner' => self::positive($query['owner'] ?? null),
            'raffle' => self::positive($query['raffle'] ?? null),
            'from' => $from,
            'to' => $to,
            'days' => $status === 'review' ? $days : '',
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{items: Collection<int, NumberPayment>, total: int, page: int, per_page: int, filters: array{q: string, status: string, method: string, gateway: string, owner: string, raffle: string, from: string, to: string, days: string}, chip: string, counts: array<string, int>}
     */
    public function search(array $query): array
    {
        $filters = $this->filters($query);
        $base = $this->baseQuery($filters);
        $counts = $this->counts($base);

        $filtered = clone $base;
        $this->applyStatus($filtered, $filters['status'], $filters['days']);

        $total = (clone $filtered)->count();
        $last = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min((int) ($query['page'] ?? 1), $last));

        // Fila "Precisa de atenção": a ocorrência mais antiga primeiro
        $direction = $filters['status'] === 'issue' ? 'asc' : 'desc';

        $items = $filtered
            ->select('number_payments.*')
            ->with([
                'raffle:id,customer_id,title,share_code,status,suspended_at,total_numbers',
                'raffle.customer:id,name,email',
                'customer:id,name,email',
            ])
            ->orderBy('number_payments.created_at', $direction)
            ->orderBy('number_payments.id', $direction)
            ->forPage($page, self::PER_PAGE)
            ->get();

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'filters' => $filters,
            'chip' => $filters['status'] !== '' ? $filters['status'] : 'all',
            'counts' => $counts,
        ];
    }

    /** @param  array{q: string, status: string, method: string, gateway: string, owner: string, raffle: string, from: string, to: string, days: string}  $filters */
    private function baseQuery(array $filters): Builder
    {
        $query = NumberPayment::query();

        if ($filters['from'] !== '') {
            $query->where('number_payments.created_at', '>=', Carbon::parse($filters['from'], config('app.timezone'))->startOfDay());
        }

        if ($filters['to'] !== '') {
            $query->where('number_payments.created_at', '<=', Carbon::parse($filters['to'], config('app.timezone'))->endOfDay());
        }

        if ($filters['method'] !== '') {
            $query->where('number_payments.method', $filters['method']);
        }

        if ($filters['gateway'] !== '') {
            $query->where('number_payments.gateway', $filters['gateway']);
        }

        if ($filters['raffle'] !== '') {
            $query->where('number_payments.raffle_id', (int) $filters['raffle']);
        }

        if ($filters['owner'] !== '') {
            $query->whereHas('raffle', fn (Builder $raffle) => $raffle->where('raffles.customer_id', (int) $filters['owner']));
        }

        $this->applySearch($query, $filters['q']);

        return $query;
    }

    private function applySearch(Builder $query, string $q): void
    {
        if ($q === '') {
            return;
        }

        $like = '%'.addcslashes($q, '%_\\').'%';
        $person = fn (Builder $customer) => $customer->where('customers.name', 'like', $like)->orWhere('customers.email', 'like', $like);

        $query->where(function (Builder $search) use ($q, $like, $person) {
            $search->where('number_payments.gateway_payment_id', 'like', $like)
                ->orWhere('number_payments.mp_payment_id', 'like', $like)
                ->orWhereHas('customer', $person)
                ->orWhereHas('raffle', fn (Builder $raffle) => $raffle->where('raffles.title', 'like', $like)
                    ->orWhere('raffles.share_code', 'like', $like)
                    ->orWhereHas('customer', $person));

            if (ctype_digit($q)) {
                $search->orWhere('number_payments.id', (int) $q)->orWhere('number_payments.raffle_id', (int) $q);
            }
        });
    }

    private function applyStatus(Builder $query, string $chip, string $days = ''): void
    {
        match ($chip) {
            '' => null,
            'issue' => $query->withIssue(),
            'review' => $query->pending()->inReview()
                ->when($days !== '', fn (Builder $stale) => $stale->where('number_payments.created_at', '<', now()->subDays((int) $days))),
            default => $query->where('number_payments.status', self::STATUS_CHIPS[$chip]),
        };
    }

    /**
     * Quantidade por chip: uma consulta agrupada por status + em análise + ocorrências em aberto.
     *
     * @return array<string, int>
     */
    private function counts(Builder $base): array
    {
        $counts = array_fill_keys(self::CHIPS, 0);

        $rows = (clone $base)->toBase()->selectRaw('number_payments.status AS status, COUNT(*) AS total')->groupBy('number_payments.status')->get();
        foreach ($rows as $row) {
            $counts['all'] += (int) $row->total;
            $chip = array_search((string) $row->status, self::STATUS_CHIPS, true);
            if ($chip !== false) {
                $counts[$chip] += (int) $row->total;
            }
        }

        $review = clone $base;
        $this->applyStatus($review, 'review');
        $counts['review'] = $review->count();

        $issue = clone $base;
        $this->applyStatus($issue, 'issue');
        $counts['issue'] = $issue->count();

        return $counts;
    }

    /** Inteiro positivo (até $max) como string, ou "". */
    private static function positive(mixed $value, int $max = PHP_INT_MAX): string
    {
        $value = is_scalar($value) ? (string) $value : '';

        return ctype_digit($value) && (int) $value > 0 && (int) $value <= $max ? (string) (int) $value : '';
    }

    /** Data Y-m-d válida ou "". */
    private static function date(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return '';
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            return '';
        }

        return $date && $date->format('Y-m-d') === $value ? $value : '';
    }
}
