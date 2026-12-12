<?php

namespace App\Http\Controllers\Platform;

use App\Models\PlatformAuditLog;
use App\Services\Platform\PlatformAuditList;
use App\Services\PlatformAudit;
use App\Support\LegacyView;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * Auditoria da gestão (só Owner, Gate platform.audit.view): lista filtrável por usuário, ação, tipo de objeto e período,
 * e detalhe com o antes/depois campo a campo. Só leitura: registros de auditoria nunca são editados nem apagados.
 */
class AuditController extends PlatformController
{
    /** Tipo de objeto (class_basename) => [rota do detalhe, Gate de leitura]. */
    private const SUBJECT_ROUTES = [
        'Customer' => ['platform.customers.show', 'platform.customers.view'],
        'Raffle' => ['platform.raffles.show', 'platform.raffles.view'],
        'Transaction' => ['platform.finance.show', 'platform.finance.view'],
        'NumberPayment' => ['platform.payments.show', 'platform.payments.view'],
    ];

    public function index(Request $request, PlatformAuditList $list): string
    {
        $result = $list->search($request->query());
        $filters = array_filter($result['filters'], fn ($value) => $value !== '');

        $rows = '';
        foreach ($result['items'] as $log) {
            $rows .= $this->row($log);
        }

        $clear = '<a class="adm-btn adm-btn--secondary" href="'.e(route('platform.audit.index')).'"><i class="bi bi-x-circle" aria-hidden="true"></i>'
            .e(__('platform.audit.toolbar.clear')).'</a>';

        $body = $rows !== ''
            ? LegacyView::render('platform/modules/audit/table', ['rows' => $rows])
            : LegacyView::render('admin/components/empty_state', [
                'icon' => $filters === [] ? 'bi-journal-check' : 'bi-search',
                'title' => e(__($filters === [] ? 'platform.audit.empty.none_title' : 'platform.audit.empty.filter_title')),
                'text' => e(__($filters === [] ? 'platform.audit.empty.none_text' : 'platform.audit.empty.filter_text')),
                'cta' => $filters === [] ? '' : $clear,
            ]);

        $content = LegacyView::render('platform/modules/audit/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('platform.nav.audit')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('platform.audit.subtitle')).'</p>',
                'actions' => '',
            ]),
            'toolbar' => $this->toolbar($list, $result['filters'], $filters !== [] ? $clear : ''),
            'body' => $body,
            'pagination' => $this->pagination(route('platform.audit.index'), $filters, $result['total'], $result['page'], $result['per_page']),
        ]);

        return $this->panel(__('platform.nav.audit'), $content, 'audit');
    }

    public function show(int $log): string
    {
        $model = PlatformAuditLog::query()->with('admin:id,name,email')->findOrFail($log);
        $changes = is_array($model->changes) ? $model->changes : [];

        $breadcrumb = '<nav class="adm-breadcrumb" aria-label="'.e(__('platform.raffles.detail.breadcrumb')).'">'
            .'<a href="'.e(route('platform.audit.index')).'">'.e(__('platform.nav.audit')).'</a>'
            .'<i class="bi bi-chevron-right" aria-hidden="true"></i><span aria-current="page">#'.$model->id.'</span></nav>';

        $summary = $this->definitionList([
            'date' => e($model->created_at?->translatedFormat(__('common.datetime_format')) ?? '—'),
            'author' => $this->author($model),
            'action' => e(PlatformAudit::label($model->action)).' <span class="adm-cell-sub adm-num">'.self::text($model->action).'</span>',
            'subject' => $this->subject($model),
            'ip' => '<span class="adm-num">'.e($model->ip ?? '—').'</span>',
            'user_agent' => self::text($model->user_agent ?? '—'),
        ]);

        $hasDiff = isset($changes['before']) || isset($changes['after']);
        $context = array_diff_key($changes, ['before' => true, 'after' => true]);

        $content = LegacyView::render('platform/modules/audit/show', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => $breadcrumb,
                'title' => e(__('platform.audit.detail.title', ['id' => $model->id])),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(PlatformAudit::label($model->action)).'</p>',
                'actions' => '',
            ]),
            'summary' => $this->card('adm-audit-summary', 'bi-journal-check', __('platform.audit.detail.summary'), $summary),
            'diff' => $this->card('adm-audit-diff', 'bi-arrow-left-right', __('platform.audit.detail.diff'), $hasDiff
                ? $this->diff((array) ($changes['before'] ?? []), (array) ($changes['after'] ?? []))
                : '<p class="adm-muted-note">'.e(__('platform.audit.detail.no_diff')).'</p>'),
            'context' => $context === [] ? '' : $this->card('adm-audit-context', 'bi-info-circle', __('platform.audit.detail.context'), $this->contextList($context)),
        ]);

        return $this->panel(__('platform.nav.audit'), $content, 'audit');
    }

    /** Texto vindo do banco: escapado e sem "{{" (não vira variável de outra view do LegacyView). */
    private static function text(string $value): string
    {
        return str_replace('{{', '{&#123;', e($value));
    }

    /** Valor gravado no JSON, legível: nulo = "—", booleano = sim/não, lista/objeto = JSON compacto. */
    private static function value(mixed $value): string
    {
        return match (true) {
            $value === null || $value === '' => '—',
            is_bool($value) => __($value ? 'platform.audit.detail.yes' : 'platform.audit.detail.no'),
            is_array($value) => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => (string) $value,
        };
    }

    private function author(PlatformAuditLog $log): string
    {
        return $log->admin
            ? self::text($log->admin->name).'<span class="adm-cell-sub">'.self::text($log->admin->email).'</span>'
            : e(__('platform.customers.detail.audit.system'));
    }

    private function subject(PlatformAuditLog $log): string
    {
        if ($log->subject_type === null) {
            return '—';
        }

        $label = e(PlatformAudit::subjectLabel($log->subject_type)).($log->subject_id ? ' #'.$log->subject_id : '');
        [$routeName, $ability] = self::SUBJECT_ROUTES[class_basename($log->subject_type)] ?? [null, null];

        if ($routeName === null || $log->subject_id === null || ! Route::has($routeName) || Gate::denies($ability)) {
            return $label;
        }

        return '<a href="'.e(route($routeName, $log->subject_id)).'">'.$label.'</a>';
    }

    /**
     * @param  array{admin: string, action: string, subject: string, from: string, to: string}  $current
     */
    private function toolbar(PlatformAuditList $list, array $current, string $clear): string
    {
        $admins = '<option value="">'.e(__('platform.audit.toolbar.admin_all')).'</option>'
            .'<option value="'.PlatformAuditList::SYSTEM.'"'.($current['admin'] === PlatformAuditList::SYSTEM ? ' selected' : '').'>'
            .e(__('platform.customers.detail.audit.system')).'</option>';
        foreach ($list->admins() as $admin) {
            $admins .= '<option value="'.$admin->id.'"'.($current['admin'] === (string) $admin->id ? ' selected' : '').'>'.self::text($admin->name).'</option>';
        }

        $actions = '<option value="">'.e(__('platform.audit.toolbar.action_all')).'</option>';
        foreach ($list->actions() as $action) {
            $actions .= '<option value="'.e($action).'"'.($current['action'] === $action ? ' selected' : '').'>'.e(PlatformAudit::label($action)).'</option>';
        }

        $subjects = '<option value="">'.e(__('platform.audit.toolbar.subject_all')).'</option>';
        foreach ($list->subjectTypes() as $type) {
            $subjects .= '<option value="'.e($type).'"'.($current['subject'] === $type ? ' selected' : '').'>'.e(PlatformAudit::subjectLabel($type)).'</option>';
        }

        return LegacyView::render('platform/modules/audit/toolbar', [
            'action' => e(route('platform.audit.index')),
            'admins' => $admins,
            'actions' => $actions,
            'subjects' => $subjects,
            'from' => e($current['from']),
            'to' => e($current['to']),
            'clear' => $clear,
        ]);
    }

    private function row(PlatformAuditLog $log): string
    {
        $link = e(route('platform.audit.show', $log->id));

        return '<tr>'
            .'<td class="adm-num" data-label="'.e(__('platform.audit.table.date')).'"><a class="adm-rl__link" href="'.$link.'">'
            .e($log->created_at?->translatedFormat(__('common.datetime_format')) ?? '—').'</a></td>'
            .'<td data-label="'.e(__('platform.audit.table.author')).'">'.($log->admin ? self::text($log->admin->name) : e(__('platform.customers.detail.audit.system')))
            .'<span class="adm-cell-sub adm-num">'.e($log->ip ?? '').'</span></td>'
            .'<td data-label="'.e(__('platform.audit.table.action')).'"><a href="'.$link.'"><strong>'.e(PlatformAudit::label($log->action)).'</strong></a></td>'
            .'<td data-label="'.e(__('platform.audit.table.subject')).'">'.$this->subject($log).'</td>'
            .'</tr>';
    }

    private function card(string $id, string $icon, string $title, string $body): string
    {
        return LegacyView::render('platform/modules/dashboard/latest', [
            'id' => $id,
            'icon' => $icon,
            'title' => e($title),
            'link' => '',
            'body' => $body,
        ]);
    }

    /** @param  array<string, string>  $items  chave (rótulo em platform.audit.detail.fields.{chave}) => HTML já escapado */
    private function definitionList(array $items): string
    {
        $rows = '';
        foreach ($items as $key => $value) {
            $rows .= '<div class="adm-dl__row"><dt>'.e(__('platform.audit.detail.fields.'.$key)).'</dt><dd>'.$value.'</dd></div>';
        }

        return '<dl class="adm-dl">'.$rows.'</dl>';
    }

    /** @param  array<array-key, mixed>  $context */
    private function contextList(array $context): string
    {
        $rows = '';
        foreach ($context as $key => $value) {
            $rows .= '<div class="adm-dl__row"><dt class="adm-num">'.self::text((string) $key).'</dt><dd>'.self::text(self::value($value)).'</dd></div>';
        }

        return '<dl class="adm-dl">'.$rows.'</dl>';
    }

    /**
     * Tabela campo | antes | depois; linhas alteradas destacadas.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     */
    private function diff(array $before, array $after): string
    {
        $rows = '';
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $field) {
            $old = array_key_exists($field, $before) ? self::value($before[$field]) : '—';
            $new = array_key_exists($field, $after) ? self::value($after[$field]) : '—';
            $changed = $old !== $new;

            $rows .= '<tr'.($changed ? ' class="is-changed"' : '').'>'
                .'<td class="adm-num" data-label="'.e(__('platform.audit.detail.field')).'">'.self::text((string) $field).'</td>'
                .'<td data-label="'.e(__('platform.audit.detail.before')).'">'.($changed ? '<del>'.self::text($old).'</del>' : self::text($old)).'</td>'
                .'<td data-label="'.e(__('platform.audit.detail.after')).'">'.($changed ? '<ins>'.self::text($new).'</ins>' : self::text($new)).'</td>'
                .'</tr>';
        }

        return '<table class="adm-table adm-table--compact adm-table--stack adm-audit-diff"><thead><tr>'
            .'<th scope="col">'.e(__('platform.audit.detail.field')).'</th>'
            .'<th scope="col">'.e(__('platform.audit.detail.before')).'</th>'
            .'<th scope="col">'.e(__('platform.audit.detail.after')).'</th>'
            .'</tr></thead><tbody>'.$rows.'</tbody></table>';
    }
}
