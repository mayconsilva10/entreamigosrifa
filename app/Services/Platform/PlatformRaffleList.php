<?php

namespace App\Services\Platform;

use App\Models\Raffle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Lista de todas as rifas da plataforma (?q=&status=&stale=&sort=&page=).
 * status = awaiting|active|finished (status puro, suspensas incluídas, como no alerta do painel) | suspended | overdue
 * (sorteio vencido e não finalizado). stale=N: aguardando liberação criadas há mais de N dias (alerta do painel).
 * Uma consulta para as contagens dos chips, uma para o total e uma para a página (dono e contadores de números carregados junto).
 */
class PlatformRaffleList
{
    public const PER_PAGE = 20;

    /** Ordem dos chips (all = sem filtro). */
    public const CHIPS = ['all', 'awaiting', 'active', 'finished', 'suspended', 'overdue'];

    public const SORTS = ['recent', 'oldest', 'draw'];

    public const STALE_MAX_DAYS = 365;

    private const STATUS_BY_CHIP = [
        'awaiting' => Raffle::STATUS_AWAITING_PAYMENT,
        'active' => Raffle::STATUS_ACTIVE,
        'finished' => Raffle::STATUS_FINISHED,
    ];

    /**
     * @param  array<string, mixed>  $query
     * @return array{items: Collection<int, Raffle>, total: int, page: int, per_page: int, q: string, status: string, stale: int, sort: string, chip: string, counts: array<string, int>}
     */
    public function search(array $query, ?Carbon $now = null): array
    {
        $now ??= now();
        $q = mb_substr(trim((string) ($query['q'] ?? '')), 0, 100);
        $status = in_array($query['status'] ?? '', array_slice(self::CHIPS, 1), true) ? (string) $query['status'] : '';
        $stale = $status === 'awaiting' ? max(0, min(self::STALE_MAX_DAYS, (int) ($query['stale'] ?? 0))) : 0;
        $sort = in_array($query['sort'] ?? '', self::SORTS, true) ? (string) $query['sort'] : 'recent';

        $base = Raffle::query();
        $this->applySearch($base, $q);

        $counts = $this->counts(clone $base, $now);

        $filtered = clone $base;
        $this->applyStatus($filtered, $status, $now);
        if ($stale > 0) {
            $filtered->where('raffles.created_at', '<', $now->copy()->subDays($stale));
        }

        $total = (clone $filtered)->count();
        $last = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min((int) ($query['page'] ?? 1), $last));

        $items = $filtered
            ->select(['raffles.id', 'raffles.customer_id', 'raffles.share_code', 'raffles.title', 'raffles.status', 'raffles.total_numbers',
                'raffles.number_price', 'raffles.currency', 'raffles.draw_date', 'raffles.winners', 'raffles.suspended_at', 'raffles.created_at'])
            ->with('customer:id,name')
            ->withNumberCounts()
            ->when($sort === 'draw', fn (Builder $builder) => $builder->orderByRaw('raffles.draw_date IS NULL')->orderBy('raffles.draw_date')->orderByDesc('raffles.id'))
            ->when($sort === 'oldest', fn (Builder $builder) => $builder->orderBy('raffles.created_at')->orderBy('raffles.id'))
            ->when($sort === 'recent', fn (Builder $builder) => $builder->orderByDesc('raffles.created_at')->orderByDesc('raffles.id'))
            ->forPage($page, self::PER_PAGE)
            ->get();

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'q' => $q,
            'status' => $status,
            'stale' => $stale,
            'sort' => $sort,
            'chip' => $status !== '' ? $status : 'all',
            'counts' => $counts,
        ];
    }

    /** Título, código de compartilhamento, dono (nome/e-mail) ou id exato. */
    private function applySearch(Builder $query, string $q): void
    {
        if ($q === '') {
            return;
        }

        $like = '%'.addcslashes($q, '%_\\').'%';

        $query->where(function (Builder $search) use ($q, $like) {
            $search->where('raffles.title', 'like', $like)
                ->orWhere('raffles.share_code', 'like', $like)
                ->orWhereHas('customer', fn (Builder $owner) => $owner->where('customers.name', 'like', $like)->orWhere('customers.email', 'like', $like));

            if (ctype_digit($q)) {
                $search->orWhere('raffles.id', (int) $q);
            }
        });
    }

    private function applyStatus(Builder $query, string $status, Carbon $now): void
    {
        match ($status) {
            'awaiting', 'active', 'finished' => $query->where('raffles.status', self::STATUS_BY_CHIP[$status]),
            'suspended' => $query->whereNotNull('raffles.suspended_at'),
            'overdue' => $query->where('raffles.status', '!=', Raffle::STATUS_FINISHED)
                ->whereNotNull('raffles.draw_date')
                ->where('raffles.draw_date', '<', $now),
            default => null,
        };
    }

    /**
     * Contagem de cada chip (com a busca aplicada), numa consulta só.
     *
     * @return array<string, int>
     */
    private function counts(Builder $query, Carbon $now): array
    {
        $row = $query->toBase()
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN raffles.status = ? THEN 1 ELSE 0 END) AS awaiting', [Raffle::STATUS_AWAITING_PAYMENT])
            ->selectRaw('SUM(CASE WHEN raffles.status = ? THEN 1 ELSE 0 END) AS active', [Raffle::STATUS_ACTIVE])
            ->selectRaw('SUM(CASE WHEN raffles.status = ? THEN 1 ELSE 0 END) AS finished', [Raffle::STATUS_FINISHED])
            ->selectRaw('SUM(CASE WHEN raffles.suspended_at IS NOT NULL THEN 1 ELSE 0 END) AS suspended')
            ->selectRaw('SUM(CASE WHEN raffles.status <> ? AND raffles.draw_date IS NOT NULL AND raffles.draw_date < ? THEN 1 ELSE 0 END) AS overdue', [Raffle::STATUS_FINISHED, $now])
            ->first();

        return [
            'all' => (int) ($row->total ?? 0),
            'awaiting' => (int) ($row->awaiting ?? 0),
            'active' => (int) ($row->active ?? 0),
            'finished' => (int) ($row->finished ?? 0),
            'suspended' => (int) ($row->suspended ?? 0),
            'overdue' => (int) ($row->overdue ?? 0),
        ];
    }
}
