<?php

namespace App\Services\Platform;

use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Tela de auditoria (só Owner): filtros ?admin={id|system}&action=&subject=&from=Y-m-d&to=Y-m-d&page=.
 * Ação e tipo de objeto só aceitam valores que já existem na tabela (o select é montado com eles).
 */
class PlatformAuditList
{
    public const PER_PAGE = 30;

    /** Filtro de autor para registros sem usuário (login falho, comando de console). */
    public const SYSTEM = 'system';

    /**
     * @param  array<string, mixed>  $query
     * @return array{admin: string, action: string, subject: string, from: string, to: string}
     */
    public function filters(array $query): array
    {
        $from = self::date($query['from'] ?? null);
        $to = self::date($query['to'] ?? null);

        if ($from !== '' && $to !== '' && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        $admin = (string) ($query['admin'] ?? '');
        $action = (string) ($query['action'] ?? '');
        $subject = (string) ($query['subject'] ?? '');

        return [
            'admin' => $admin === self::SYSTEM || ctype_digit($admin) ? $admin : '',
            'action' => in_array($action, $this->actions(), true) ? $action : '',
            'subject' => in_array($subject, $this->subjectTypes(), true) ? $subject : '',
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{items: Collection<int, PlatformAuditLog>, total: int, page: int, per_page: int, filters: array{admin: string, action: string, subject: string, from: string, to: string}}
     */
    public function search(array $query): array
    {
        $filters = $this->filters($query);
        $builder = $this->apply(PlatformAuditLog::query(), $filters);

        $total = (clone $builder)->count();
        $last = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min((int) ($query['page'] ?? 1), $last));

        $items = $builder->with('admin:id,name,email')
            ->orderByDesc('id')
            ->forPage($page, self::PER_PAGE)
            ->get();

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'filters' => $filters,
        ];
    }

    /** @return Collection<int, PlatformAdmin> */
    public function admins(): Collection
    {
        return PlatformAdmin::query()->orderBy('name')->get(['id', 'name']);
    }

    /** @return list<string> */
    public function actions(): array
    {
        return once(fn (): array => PlatformAuditLog::query()->distinct()->orderBy('action')->pluck('action')->map(fn ($value) => (string) $value)->all());
    }

    /** @return list<string> */
    public function subjectTypes(): array
    {
        return once(fn (): array => PlatformAuditLog::query()->whereNotNull('subject_type')->distinct()->orderBy('subject_type')
            ->pluck('subject_type')->map(fn ($value) => (string) $value)->all());
    }

    /**
     * @param  Builder<PlatformAuditLog>  $builder
     * @param  array{admin: string, action: string, subject: string, from: string, to: string}  $filters
     * @return Builder<PlatformAuditLog>
     */
    private function apply(Builder $builder, array $filters): Builder
    {
        return $builder
            ->when($filters['admin'] === self::SYSTEM, fn (Builder $query) => $query->whereNull('platform_admin_id'))
            ->when(ctype_digit($filters['admin']), fn (Builder $query) => $query->where('platform_admin_id', (int) $filters['admin']))
            ->when($filters['action'] !== '', fn (Builder $query) => $query->where('action', $filters['action']))
            ->when($filters['subject'] !== '', fn (Builder $query) => $query->where('subject_type', $filters['subject']))
            ->when($filters['from'] !== '', fn (Builder $query) => $query->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay()))
            ->when($filters['to'] !== '', fn (Builder $query) => $query->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay()));
    }

    private static function date(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return '';
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)->format('Y-m-d') === $value ? $value : '';
        } catch (Throwable) {
            return '';
        }
    }
}
