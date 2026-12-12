<?php

namespace App\Http\Controllers\Platform;

use App\Services\Platform\PlatformOperations;
use App\Support\AdminUi;
use App\Support\LegacyView;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Operação (saúde do sistema, só Owner): heartbeat dos comandos agendados (vermelho se atrasado > 2× o intervalo),
 * jobs com falha (reenviar/apagar), credenciais do Mercado Pago da plataforma (só sim/não), debug em produção
 * e últimos erros do laravel.log mascarados. Rodar comando / reenviar / apagar job é auditado em PlatformOperations.
 */
class OperationsController extends PlatformController
{
    public function __construct(private PlatformOperations $operations) {}

    public function index(): string
    {
        $canManage = Gate::allows('platform.operations.manage');
        $failedJobs = $this->operations->failedJobs();
        [$items, $problems] = $this->health($failedJobs['count'], $canManage);

        $content = LegacyView::render('platform/modules/operations/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('platform.nav.operations')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('platform.operations.subtitle')).'</p>',
                'actions' => '',
            ]),
            'count' => $problems > 0 ? '<span class="adm-count">'.$problems.'</span>' : '',
            'items' => $items,
            'logs' => $this->logs(),
            'failed_jobs' => $this->failedJobs($failedJobs, $canManage),
        ]);

        return $this->panel(__('platform.nav.operations'), $content, 'operations');
    }

    public function run(string $command): RedirectResponse
    {
        $result = $this->operations->run($command);
        $name = __('platform.operations.commands.'.$command.'.title');

        return $this->back($result['status'] === 'ok' ? 'success' : 'danger', __('platform.operations.flash.run_'.$result['status'], [
            'command' => $name,
            'output' => $result['output'] === '' ? '—' : $result['output'],
        ]));
    }

    public function retry(string $job): RedirectResponse
    {
        abort_if($this->operations->findFailedJob($job) === null, 404);

        return $this->operations->retryFailedJob($job)
            ? $this->back('success', __('platform.operations.flash.retried'))
            : $this->back('danger', __('platform.operations.flash.action_failed'));
    }

    public function forget(string $job): RedirectResponse
    {
        abort_if($this->operations->findFailedJob($job) === null, 404);

        return $this->operations->forgetFailedJob($job)
            ? $this->back('success', __('platform.operations.flash.deleted'))
            : $this->back('danger', __('platform.operations.flash.action_failed'));
    }

    private function back(string $type, string $message): RedirectResponse
    {
        return redirect()->route('platform.operations.index')->with('toast', [$type, $message]);
    }

    /** Texto vindo do log/banco: escapado e sem "{{" (não vira variável de outra view do LegacyView). */
    private static function text(string $value): string
    {
        return str_replace('{{', '{&#123;', e($value));
    }

    private static function datetime(?CarbonInterface $date): string
    {
        return $date?->translatedFormat(__('common.datetime_format')) ?? '—';
    }

    private function item(string $tone, string $icon, string $title, string $text, string $action = ''): string
    {
        return LegacyView::render('platform/modules/dashboard/alert_item', [
            'tone' => $tone,
            'icon' => $icon,
            'title' => e($title),
            'text' => $text,
            'action' => $action,
        ]);
    }

    /**
     * Cartões de saúde (comandos, jobs, credenciais, debug) e quantos estão com problema.
     *
     * @return array{0: string, 1: int}
     */
    private function health(int $failedCount, bool $canManage): array
    {
        $items = '';
        $problems = 0;

        foreach ($this->operations->heartbeats() as $slug => $heartbeat) {
            $key = 'platform.operations.commands.'.$slug;
            $every = trans_choice('platform.operations.every_minutes', $heartbeat['interval'], ['count' => $heartbeat['interval']]);
            $text = $heartbeat['last'] === null
                ? __('platform.operations.heartbeat.never', ['every' => $every])
                : __($heartbeat['late'] ? 'platform.operations.heartbeat.late' : 'platform.operations.heartbeat.ok', [
                    'date' => self::datetime($heartbeat['last']),
                    'ago' => $heartbeat['last']->diffForHumans(),
                    'every' => $every,
                ]);
            $problems += $heartbeat['late'] ? 1 : 0;

            $items .= $this->item(
                $heartbeat['late'] ? 'danger' : 'ok',
                $heartbeat['late'] ? 'bi-exclamation-triangle-fill' : 'bi-check-circle-fill',
                __($key.'.title').' · '.__($heartbeat['late'] ? 'platform.operations.status.late' : 'platform.operations.status.ok'),
                '<span class="adm-num">'.e($heartbeat['command']).'</span> — '.e($text),
                $canManage ? LegacyView::render('platform/modules/operations/run_form', [
                    'action' => e(route('platform.operations.run', $slug)),
                ]) : '',
            );
        }

        $problems += $failedCount > 0 ? 1 : 0;
        $items .= $this->item(
            $failedCount > 0 ? 'pending' : 'ok',
            $failedCount > 0 ? 'bi-inboxes' : 'bi-check-circle-fill',
            trans_choice('platform.operations.failed_jobs.summary', $failedCount, ['count' => AdminUi::integer($failedCount)]),
            e(__($failedCount > 0 ? 'platform.operations.failed_jobs.summary_text' : 'platform.operations.failed_jobs.summary_ok')),
            $failedCount > 0 ? '<a class="adm-btn adm-btn--secondary adm-btn--sm adm-attention__cta" href="#adm-failed-jobs-title">'
                .e(__('platform.dashboard.alerts.view')).'<i class="bi bi-arrow-right" aria-hidden="true"></i></a>' : '',
        );

        $checks = $this->operations->checks();
        $yesNo = fn (bool $value): string => __($value ? 'platform.operations.credentials.yes' : 'platform.operations.credentials.no');
        $problems += $checks['platform_gateway'] ? 0 : 1;
        $items .= $this->item(
            $checks['platform_gateway'] ? 'ok' : 'danger',
            $checks['platform_gateway'] ? 'bi-shield-lock' : 'bi-shield-exclamation',
            __($checks['platform_gateway'] ? 'platform.operations.credentials.configured' : 'platform.operations.credentials.missing'),
            e(__('platform.operations.credentials.text', [
                'platform' => $yesNo($checks['platform_gateway']),
                'oauth' => $yesNo($checks['mp_oauth']),
                'webhook' => $yesNo($checks['mp_webhook']),
            ])),
        );

        $problems += $checks['debug_in_production'] ? 1 : 0;
        $items .= $this->item(
            $checks['debug_in_production'] ? 'danger' : ($checks['debug'] ? 'pending' : 'ok'),
            $checks['debug_in_production'] ? 'bi-bug' : 'bi-check-circle-fill',
            __(match (true) {
                $checks['debug_in_production'] => 'platform.operations.debug.production',
                $checks['debug'] => 'platform.operations.debug.on',
                default => 'platform.operations.debug.off',
            }),
            e(__('platform.operations.debug.text', ['environment' => $checks['environment']])),
        );

        return [$items, $problems];
    }

    /**
     * @param  array{count: int, items: list<array{id: string, job: string, connection: string, queue: string, failed_at: CarbonInterface|null, exception: string}>}  $failedJobs
     */
    private function failedJobs(array $failedJobs, bool $canManage): string
    {
        $items = '';
        foreach ($failedJobs['items'] as $job) {
            $items .= '<li class="adm-owner-item adm-op-job">'
                .'<div class="adm-owner-item__text"><strong>'.self::text($job['job']).'</strong>'
                .'<span class="adm-cell-sub">'.self::text($job['connection'].' / '.$job['queue']).' · '.e(self::datetime($job['failed_at'])).'</span>'
                .'<span class="adm-cell-sub adm-op-log">'.self::text($job['exception']).'</span></div>'
                .($canManage ? LegacyView::render('platform/modules/operations/failed_job_actions', [
                    'retry' => e(route('platform.operations.failed-jobs.retry', $job['id'])),
                    'delete' => e(route('platform.operations.failed-jobs.destroy', $job['id'])),
                ]) : '')
                .'</li>';
        }

        $more = $failedJobs['count'] > count($failedJobs['items'])
            ? '<p class="adm-muted-note">'.e(__('platform.operations.failed_jobs.more', ['count' => AdminUi::integer(count($failedJobs['items'])), 'total' => AdminUi::integer($failedJobs['count'])])).'</p>'
            : '';

        return LegacyView::render('platform/modules/dashboard/latest', [
            'id' => 'adm-failed-jobs',
            'icon' => 'bi-inboxes',
            'title' => e(__('platform.operations.failed_jobs.title')),
            'link' => $failedJobs['count'] > 0 ? '<span class="adm-count">'.AdminUi::integer($failedJobs['count']).'</span>' : '',
            'body' => $items === ''
                ? '<p class="adm-muted-note">'.e(__('platform.operations.failed_jobs.empty')).'</p>'
                : '<ul class="adm-owner-list">'.$items.'</ul>'.$more,
        ]);
    }

    private function logs(): string
    {
        $rows = '';
        foreach ($this->operations->recentErrors() as $entry) {
            $rows .= '<tr>'
                .'<td class="adm-num" data-label="'.e(__('platform.operations.logs.date')).'">'.e(self::datetime($entry['date'])).'</td>'
                .'<td data-label="'.e(__('platform.operations.logs.level')).'">'.AdminUi::badge('rejected', $entry['level']).'</td>'
                .'<td class="adm-op-log" data-label="'.e(__('platform.operations.logs.message')).'">'.self::text($entry['message']).'</td>'
                .'</tr>';
        }

        return LegacyView::render('platform/modules/dashboard/latest', [
            'id' => 'adm-op-logs',
            'icon' => 'bi-journal-text',
            'title' => e(__('platform.operations.logs.title', ['limit' => PlatformOperations::LOG_LIMIT])),
            'link' => '',
            'body' => '<p class="adm-hint">'.e(__('platform.operations.logs.hint')).'</p>'.($rows === ''
                ? '<p class="adm-muted-note">'.e(__('platform.operations.logs.empty')).'</p>'
                : '<table class="adm-table adm-table--compact adm-table--stack"><thead><tr>'
                    .'<th scope="col">'.e(__('platform.operations.logs.date')).'</th>'
                    .'<th scope="col">'.e(__('platform.operations.logs.level')).'</th>'
                    .'<th scope="col">'.e(__('platform.operations.logs.message')).'</th>'
                    .'</tr></thead><tbody>'.$rows.'</tbody></table>'),
        ]);
    }
}
