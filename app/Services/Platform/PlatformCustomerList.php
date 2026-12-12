<?php

namespace App\Services\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Lista de donos de rifa da gestão (?q=&status=&mp=&sort=&page=). Dono = cliente com pelo menos uma rifa.
 * Filtros: status=active|blocked e mp=connected|error|none (o alerta do painel usa ?mp=error). Uma consulta para as contagens
 * dos chips, uma para o total e uma para a página. Os tokens do Mercado Pago nunca são carregados (só a flag mp_connected).
 */
class PlatformCustomerList
{
    public const PER_PAGE = 20;

    public const STATUSES = ['active', 'blocked'];

    public const MP_FILTERS = ['connected', 'error', 'none'];

    /** Ordem dos chips (all = sem filtro). */
    public const CHIPS = ['all', 'active', 'connected', 'error', 'none', 'blocked'];

    public const SORTS = ['recent', 'oldest', 'volume'];

    private const TOKEN_PRESENT = Customer::MERCADO_PAGO_OAUTH_SQL;

    private const TOKEN_ERROR = Customer::MERCADO_PAGO_TOKEN_ERROR_SQL;

    /**
     * @param  array<string, mixed>  $query
     * @param  bool  $withVolume  soma dos pagamentos aprovados (só para quem pode ver dinheiro)
     * @return array{items: Collection<int, Customer>, total: int, page: int, per_page: int, q: string, status: string, mp: string, sort: string, chip: string, counts: array<string, int>}
     */
    public function search(array $query, bool $withVolume): array
    {
        $q = mb_substr(trim((string) ($query['q'] ?? '')), 0, 100);
        $status = in_array($query['status'] ?? '', self::STATUSES, true) ? (string) $query['status'] : '';
        $mp = in_array($query['mp'] ?? '', self::MP_FILTERS, true) ? (string) $query['mp'] : '';
        $sorts = $withVolume ? self::SORTS : array_diff(self::SORTS, ['volume']);
        $sort = in_array($query['sort'] ?? '', $sorts, true) ? (string) $query['sort'] : 'recent';

        $base = Customer::query()->owners();
        $this->applySearch($base, $q);

        $counts = $this->counts(clone $base);

        $filtered = clone $base;
        $this->applyStatus($filtered, $status);
        $this->applyMercadoPago($filtered, $mp);

        $total = (clone $filtered)->count();
        $last = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min((int) ($query['page'] ?? 1), $last));

        $items = $filtered
            ->select(['customers.id', 'customers.name', 'customers.email', 'customers.phone', 'customers.created_at',
                'customers.last_login_at', 'customers.blocked_at'])
            ->selectRaw(self::TOKEN_ERROR.' AS mp_error_at')
            ->selectRaw('CASE WHEN '.self::TOKEN_PRESENT.' THEN 1 ELSE 0 END AS mp_connected')
            ->withCount(['raffles', 'raffles as active_raffles_count' => fn (Builder $raffles) => $raffles->where('status', Raffle::STATUS_ACTIVE)])
            ->when($withVolume, fn (Builder $builder) => $builder->withSum(
                ['receivedNumberPayments as approved_volume' => fn (Builder $payments) => $payments->where('number_payments.status', NumberPayment::STATUS_APPROVED)],
                'amount',
            ))
            ->when($sort === 'volume', fn (Builder $builder) => $builder->orderByDesc('approved_volume'))
            ->when($sort === 'oldest', fn (Builder $builder) => $builder->orderBy('customers.created_at')->orderBy('customers.id'))
            ->when($sort !== 'oldest', fn (Builder $builder) => $builder->orderByDesc('customers.created_at')->orderByDesc('customers.id'))
            ->forPage($page, self::PER_PAGE)
            ->get();

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'q' => $q,
            'status' => $status,
            'mp' => $mp,
            'sort' => $sort,
            'chip' => $status !== '' ? $status : ($mp !== '' ? $mp : 'all'),
            'counts' => $counts,
        ];
    }

    /** Nome, e-mail, telefone (só dígitos) ou id exato. */
    private function applySearch(Builder $query, string $q): void
    {
        if ($q === '') {
            return;
        }

        $digits = preg_replace('/\D+/', '', $q);
        $like = '%'.addcslashes($q, '%_\\').'%';

        $query->where(function (Builder $search) use ($q, $digits, $like) {
            $search->where('customers.name', 'like', $like)->orWhere('customers.email', 'like', $like);

            if (strlen($digits) >= 4) {
                $search->orWhere('customers.phone', 'like', '%'.$digits.'%');
            }

            if (ctype_digit($q)) {
                $search->orWhere('customers.id', (int) $q);
            }
        });
    }

    private function applyStatus(Builder $query, string $status): void
    {
        match ($status) {
            'active' => $query->whereHas('raffles', fn (Builder $raffles) => $raffles->where('status', Raffle::STATUS_ACTIVE)),
            'blocked' => $query->whereNotNull('customers.blocked_at'),
            default => null,
        };
    }

    private function applyMercadoPago(Builder $query, string $mp): void
    {
        match ($mp) {
            'connected' => $query->whereRaw(self::TOKEN_PRESENT)->whereRaw(self::TOKEN_ERROR.' IS NULL'),
            'error' => $query->whereRaw(self::TOKEN_ERROR.' IS NOT NULL'),
            'none' => $query->whereRaw('NOT '.self::TOKEN_PRESENT)->whereRaw(self::TOKEN_ERROR.' IS NULL'),
            default => null,
        };
    }

    /**
     * Contagem de cada chip (com a busca aplicada), numa consulta só.
     *
     * @return array<string, int>
     */
    private function counts(Builder $query): array
    {
        $active = 'EXISTS (SELECT 1 FROM raffles WHERE raffles.customer_id = customers.id AND raffles.status = '.Raffle::STATUS_ACTIVE.')';

        $row = $query->toBase()
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(CASE WHEN {$active} THEN 1 ELSE 0 END) AS active")
            ->selectRaw('SUM(CASE WHEN '.self::TOKEN_PRESENT.' AND '.self::TOKEN_ERROR.' IS NULL THEN 1 ELSE 0 END) AS connected')
            ->selectRaw('SUM(CASE WHEN '.self::TOKEN_ERROR.' IS NOT NULL THEN 1 ELSE 0 END) AS with_error')
            ->selectRaw('SUM(CASE WHEN NOT '.self::TOKEN_PRESENT.' AND '.self::TOKEN_ERROR.' IS NULL THEN 1 ELSE 0 END) AS without_mp')
            ->selectRaw('SUM(CASE WHEN customers.blocked_at IS NOT NULL THEN 1 ELSE 0 END) AS blocked')
            ->first();

        return [
            'all' => (int) ($row->total ?? 0),
            'active' => (int) ($row->active ?? 0),
            'connected' => (int) ($row->connected ?? 0),
            'error' => (int) ($row->with_error ?? 0),
            'none' => (int) ($row->without_mp ?? 0),
            'blocked' => (int) ($row->blocked ?? 0),
        ];
    }
}
