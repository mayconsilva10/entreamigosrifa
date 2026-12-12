<?php

namespace App\Services\Platform;

use App\Models\Transaction;
use App\Services\AdminPaymentHistory;
use App\Services\Gateways\Platform\PlatformGateway;
use App\Services\Gateways\Platform\PlatformGateways;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Throwable;

/**
 * Financeiro da gestão: tarifas de liberação (transactions = receita da plataforma) de todos os donos.
 * Filtros: ?from=Y-m-d&to=Y-m-d (criação), status=approved|pending|refunded|failed, gateway=chave do registro
 * rifa.platform_gateways (mercadopago, asaas...) ou manual, q (título/código da rifa, dono nome/e-mail, id no gateway,
 * id da transação ou da rifa), page.
 * O valor de cada tarifa vem do payload (AdminPaymentHistory::amount), por isso os totais são somados em PHP, em lotes.
 */
class PlatformFinance
{
    public const PER_PAGE = 25;

    /** Ordem dos chips de situação (all = sem filtro). */
    public const CHIPS = ['all', 'approved', 'pending', 'refunded', 'failed'];

    /** Grupos com total em dinheiro no topo da tela. */
    public const TOTALS = ['approved', 'pending', 'refunded'];

    /** Situação do gateway por grupo (o que não está aqui é "failed": recusado, cancelado, desconhecido). */
    private const STATUS_GROUPS = [
        'approved' => ['approved'],
        'pending' => ['pending', 'in_process', 'authorized', 'in_mediation', 'in_review'],
        'refunded' => ['refunded', 'charged_back'],
    ];

    private const CHUNK = 500;

    public static function group(?string $status): string
    {
        foreach (self::STATUS_GROUPS as $group => $statuses) {
            if (in_array((string) $status, $statuses, true)) {
                return $group;
            }
        }

        return 'failed';
    }

    public function __construct(private PlatformGateways $gateways) {}

    /**
     * Opções do filtro de gateway: as chaves do registro da plataforma e "manual" (liberação pela gestão).
     *
     * @return list<string>
     */
    public function gatewayFilters(): array
    {
        return [...array_keys($this->gateways->all()), PlatformRaffleActions::GATEWAY_MANUAL];
    }

    /**
     * Gateway em que a tarifa foi cobrada (registro, com a conta salva dele; o Mercado Pago sem conta salva usa o .env);
     * null = manual/cupom ou fora do registro.
     */
    public function gatewayFor(Transaction $transaction): ?PlatformGateway
    {
        $key = $transaction->gatewayKey();

        return $key !== null ? $this->gateways->get($key) : null;
    }

    /** Nome do gateway da tarifa para exibição ("Manual" traduzido; fora do registro, o valor gravado). */
    public static function gatewayLabel(Transaction $transaction): string
    {
        return $transaction->gateway === PlatformRaffleActions::GATEWAY_MANUAL
            ? __('platform.finance.gateways.manual')
            : $transaction->gatewayLabel();
    }

    /** Nome de uma opção do filtro de gateway. */
    public function filterLabel(string $gateway): string
    {
        return $gateway === PlatformRaffleActions::GATEWAY_MANUAL
            ? __('platform.finance.gateways.manual')
            : $this->gateways->classFor($gateway)::fromAccount(null)->label();
    }

    /**
     * Filtros normalizados da query string.
     *
     * @param  array<string, mixed>  $query
     * @return array{q: string, status: string, gateway: string, from: string, to: string}
     */
    public function filters(array $query): array
    {
        $from = self::date($query['from'] ?? null);
        $to = self::date($query['to'] ?? null);

        if ($from !== '' && $to !== '' && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [
            'q' => mb_substr(trim((string) ($query['q'] ?? '')), 0, 100),
            'status' => in_array($query['status'] ?? '', array_slice(self::CHIPS, 1), true) ? (string) $query['status'] : '',
            'gateway' => in_array($query['gateway'] ?? '', $this->gatewayFilters(), true) ? (string) $query['gateway'] : '',
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{items: Collection<int, Transaction>, total: int, page: int, per_page: int, filters: array{q: string, status: string, gateway: string, from: string, to: string}, chip: string, counts: array<string, int>, totals: array<string, array{amount: float, count: int}>}
     */
    public function search(array $query): array
    {
        $filters = $this->filters($query);

        $base = $this->baseQuery($filters);
        $counts = $this->counts(clone $base);
        $totals = $this->totals(clone $base);

        $filtered = clone $base;
        $this->applyStatus($filtered, $filters['status']);

        $total = (clone $filtered)->count();
        $last = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min((int) ($query['page'] ?? 1), $last));

        $items = $this->withRelations($filtered)
            ->orderByDesc('transactions.created_at')
            ->orderByDesc('transactions.id')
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
            'totals' => $totals,
        ];
    }

    /**
     * Transações do filtro (com situação) para o CSV, em lotes, da mais antiga para a mais recente.
     *
     * @param  array{q: string, status: string, gateway: string, from: string, to: string}  $filters
     * @return LazyCollection<int, Transaction>
     */
    public function export(array $filters): LazyCollection
    {
        $query = $this->baseQuery($filters);
        $this->applyStatus($query, $filters['status']);

        return $this->withRelations($query)->lazyById(self::CHUNK, 'transactions.id', 'id');
    }

    /** @param  array{q: string, status: string, gateway: string, from: string, to: string}  $filters */
    private function baseQuery(array $filters): Builder
    {
        $query = Transaction::query();

        if ($filters['from'] !== '') {
            $query->where('transactions.created_at', '>=', Carbon::parse($filters['from'], config('app.timezone'))->startOfDay());
        }

        if ($filters['to'] !== '') {
            $query->where('transactions.created_at', '<=', Carbon::parse($filters['to'], config('app.timezone'))->endOfDay());
        }

        match ($filters['gateway']) {
            '' => null,
            PlatformRaffleActions::GATEWAY_MANUAL => $query->where('transactions.gateway', PlatformRaffleActions::GATEWAY_MANUAL),
            default => $query->forGateway($filters['gateway']),
        };

        $this->applySearch($query, $filters['q']);

        return $query;
    }

    private function withRelations(Builder $query): Builder
    {
        return $query->select('transactions.*')->with([
            'raffle:id,customer_id,title,share_code,status,suspended_at,total_numbers,number_price,currency',
            'raffle.customer:id,name,email',
        ]);
    }

    private function applySearch(Builder $query, string $q): void
    {
        if ($q === '') {
            return;
        }

        $like = '%'.addcslashes($q, '%_\\').'%';

        $query->where(function (Builder $search) use ($q, $like) {
            $search->where('transactions.gateway_reference', 'like', $like)
                ->orWhereHas('raffle', fn (Builder $raffle) => $raffle->where('raffles.title', 'like', $like)
                    ->orWhere('raffles.share_code', 'like', $like)
                    ->orWhereHas('customer', fn (Builder $owner) => $owner->where('customers.name', 'like', $like)->orWhere('customers.email', 'like', $like)));

            if (ctype_digit($q)) {
                $search->orWhere('transactions.id', (int) $q)->orWhere('transactions.raffle_id', (int) $q);
            }
        });
    }

    private function applyStatus(Builder $query, string $group): void
    {
        if ($group === '') {
            return;
        }

        if ($group === 'failed') {
            $known = array_merge(...array_values(self::STATUS_GROUPS));
            $query->where(fn (Builder $failed) => $failed->whereNull('transactions.status')->orWhereNotIn('transactions.status', $known));

            return;
        }

        $query->whereIn('transactions.status', self::STATUS_GROUPS[$group]);
    }

    /**
     * Quantidade por chip, numa consulta agrupada por status.
     *
     * @return array<string, int>
     */
    private function counts(Builder $query): array
    {
        $counts = array_fill_keys(self::CHIPS, 0);

        $rows = $query->toBase()->selectRaw('transactions.status AS status, COUNT(*) AS total')->groupBy('transactions.status')->get();
        foreach ($rows as $row) {
            $counts['all'] += (int) $row->total;
            $counts[self::group($row->status)] += (int) $row->total;
        }

        return $counts;
    }

    /**
     * Soma (em centavos, para não acumular erro) e quantidade de aprovadas, pendentes e estornadas.
     *
     * @return array<string, array{amount: float, count: int}>
     */
    private function totals(Builder $query): array
    {
        $cents = array_fill_keys(self::TOTALS, 0);
        $counts = array_fill_keys(self::TOTALS, 0);
        $statuses = array_merge(...array_map(fn (string $group) => self::STATUS_GROUPS[$group], self::TOTALS));

        $query->whereIn('transactions.status', $statuses)
            ->select(['transactions.id', 'transactions.raffle_id', 'transactions.status', 'transactions.payload'])
            ->with('raffle:id,total_numbers,number_price,currency')
            ->lazyById(self::CHUNK, 'transactions.id', 'id')
            ->each(function (Transaction $transaction) use (&$cents, &$counts) {
                $group = self::group($transaction->status);
                $cents[$group] += (int) round(AdminPaymentHistory::amount($transaction) * 100);
                $counts[$group]++;
            });

        $totals = [];
        foreach (self::TOTALS as $group) {
            $totals[$group] = ['amount' => $cents[$group] / 100.0, 'count' => $counts[$group]];
        }

        return $totals;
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
