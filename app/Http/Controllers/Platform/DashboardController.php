<?php

namespace App\Http\Controllers\Platform;

use App\Models\Customer;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Platform\PlatformDashboard;
use App\Support\AdminUi;
use App\Support\LegacyView;
use App\Support\Money;
use App\Support\PersonalData;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * Painel da gestão: KPIs do período com variação, receita diária de tarifas, alertas e listas curtas.
 * Valores financeiros só para quem tem platform.finance.view; volume e alertas de pagamento só com platform.payments.view.
 */
class DashboardController extends PlatformController
{
    public function index(Request $request, PlatformDashboard $dashboard): string
    {
        $summary = $dashboard->summary(PlatformDashboard::period($request->query('period')));
        $canFinance = Gate::allows('platform.finance.view');
        $canPayments = Gate::allows('platform.payments.view');

        $content = LegacyView::render('platform/modules/dashboard/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('platform.dashboard.title')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('platform.dashboard.subtitle')).'</p>',
                'actions' => $this->periods($summary['period']),
            ]),
            'kpis' => $this->kpis($summary, $canFinance, $canPayments),
            'alerts' => $this->alerts($summary['alerts'], $canPayments),
            'main' => ($canFinance ? $this->chart($summary['revenue']) : '').$this->latestReleases($summary['latest_releases'], $canFinance),
            'aside' => $this->latestOwners($summary['latest_owners']),
        ]);

        return $this->panel(__('platform.dashboard.title'), $content, 'dashboard');
    }

    private function periods(int $current): string
    {
        $chips = '';
        foreach (PlatformDashboard::PERIODS as $days) {
            $active = $days === $current;
            $chips .= '<a class="adm-chip adm-chip--plain'.($active ? ' is-active' : '').'"'.($active ? ' aria-current="page"' : '')
                .' href="'.e(route('platform.dashboard', ['period' => $days])).'">'.e(__('platform.dashboard.period.days', ['days' => $days])).'</a>';
        }

        return '<nav class="adm-chips" aria-label="'.e(__('platform.dashboard.period.label')).'">'.$chips.'</nav>';
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function kpis(array $summary, bool $canFinance, bool $canPayments): string
    {
        $period = $summary['period'];
        $raffles = $summary['raffles'];
        $owners = $summary['owners'];
        $kpis = '';

        if ($canFinance) {
            $revenue = $summary['revenue'];
            $kpis .= AdminUi::kpi([
                'label' => e(__('platform.dashboard.kpi.revenue')),
                'value' => e(Money::format($revenue['current'], $revenue['currency'])),
                'raw' => $revenue['current'],
                'format' => 'money',
                'currency' => $revenue['currency'],
                'icon' => 'bi-cash-coin',
                'hint' => $this->delta($revenue['change'], $revenue['current'] > 0, $period),
            ]);
        }

        if ($canPayments) {
            $volume = $summary['volume'];
            $primary = (string) (array_key_first($volume['current']) ?? config('rifa.default_currency', 'BRL'));
            $kpis .= AdminUi::kpi([
                'label' => e(__('platform.dashboard.kpi.volume')),
                'value' => e($this->money($volume['current'])),
                'icon' => 'bi-graph-up-arrow',
                'hint' => count($volume['current']) <= 1
                    ? $this->delta(
                        PlatformDashboard::change($volume['current'][$primary] ?? 0, $volume['previous'][$primary] ?? 0),
                        ($volume['current'][$primary] ?? 0) > 0,
                        $period,
                    )
                    : e(__('platform.dashboard.kpi.volume_currencies')),
            ] + (count($volume['current']) === 1 ? ['raw' => $volume['current'][$primary], 'format' => 'money', 'currency' => $primary] : []));
        }

        foreach (['created' => 'bi-ticket-detailed', 'released' => 'bi-unlock', 'finished' => 'bi-flag'] as $key => $icon) {
            $kpis .= AdminUi::kpi([
                'label' => e(__('platform.dashboard.kpi.raffles_'.$key)),
                'value' => AdminUi::integer($raffles[$key]['current']),
                'raw' => $raffles[$key]['current'],
                'icon' => $icon,
                'hint' => $this->delta($raffles[$key]['change'], $raffles[$key]['current'] > 0, $period),
            ]);
        }

        $kpis .= AdminUi::kpi([
            'label' => e(__('platform.dashboard.kpi.new_owners')),
            'value' => AdminUi::integer($owners['new']['current']),
            'raw' => $owners['new']['current'],
            'icon' => 'bi-person-plus',
            'hint' => $this->delta($owners['new']['change'], $owners['new']['current'] > 0, $period),
        ]);

        $kpis .= AdminUi::kpi([
            'label' => e(__('platform.dashboard.kpi.connected')),
            'value' => $owners['connected_percent'].'%',
            'raw' => $owners['connected_percent'],
            'format' => 'percent',
            'icon' => 'bi-plug',
            'hint' => e(__('platform.dashboard.kpi.connected_hint', [
                'connected' => AdminUi::integer($owners['connected']),
                'total' => AdminUi::integer($owners['total']),
            ])),
        ]);

        return '<section class="adm-kpis" aria-label="'.e(__('platform.dashboard.kpi.region')).'">'.$kpis.'</section>';
    }

    /** Variação vs. período anterior: seta + % (sem base de comparação: "novo" ou "sem movimento"). */
    private function delta(?int $change, bool $hasCurrent, int $period): string
    {
        $versus = '<span class="adm-delta__vs">'.e(__('platform.dashboard.delta.versus', ['days' => $period])).'</span>';

        if ($change === null) {
            return '<span class="adm-delta adm-delta--flat">'.e(__($hasCurrent ? 'platform.dashboard.delta.new' : 'platform.dashboard.delta.none')).'</span>';
        }

        [$tone, $icon, $sign] = match (true) {
            $change > 0 => ['up', 'bi-arrow-up-right', '+'],
            $change < 0 => ['down', 'bi-arrow-down-right', ''],
            default => ['flat', 'bi-dash', ''],
        };

        return '<span class="adm-delta adm-delta--'.$tone.'"><i class="bi '.$icon.'" aria-hidden="true"></i>'.$sign.$change.'%</span> '.$versus;
    }

    /** Valores por moeda: "R$ 10,00 · US$ 5,00". Sem valores = zero na moeda padrão. */
    private function money(array $amounts): string
    {
        if ($amounts === []) {
            return Money::format(0);
        }

        return implode(' · ', array_map(fn ($currency, $value) => Money::format($value, $currency), array_keys($amounts), $amounts));
    }

    /**
     * @param  array{payment_issues: int, token_errors: int, stale_reviews: int, stale_awaiting: int}  $alerts
     */
    private function alerts(array $alerts, bool $canPayments): string
    {
        $definitions = [
            'payment_issues' => ['danger', 'bi-exclamation-triangle-fill', 'platform.payments.index', ['issue' => 'open'], true],
            'stale_reviews' => ['pending', 'bi-clock-history', 'platform.payments.index', ['review' => 'stale', 'days' => PlatformDashboard::STALE_REVIEW_DAYS], true],
            'token_errors' => ['danger', 'bi-plug', 'platform.customers.index', ['mp' => 'error'], false],
            'stale_awaiting' => ['pending', 'bi-hourglass-split', 'platform.raffles.index', ['status' => 'awaiting', 'stale' => PlatformDashboard::STALE_AWAITING_DAYS], false],
        ];

        $items = '';
        $count = 0;
        foreach ($definitions as $key => [$tone, $icon, $routeName, $query, $needsPayments]) {
            if (($needsPayments && ! $canPayments) || $alerts[$key] === 0) {
                continue;
            }

            $count++;
            $link = $this->listLink($routeName, $query);
            $items .= LegacyView::render('platform/modules/dashboard/alert_item', [
                'tone' => $tone,
                'icon' => $icon,
                'title' => e(trans_choice('platform.dashboard.alerts.'.$key, $alerts[$key], [
                    'count' => AdminUi::integer($alerts[$key]),
                    'days' => $key === 'stale_reviews' ? PlatformDashboard::STALE_REVIEW_DAYS : PlatformDashboard::STALE_AWAITING_DAYS,
                ])),
                'text' => e(__('platform.dashboard.alerts.'.$key.'_text')),
                'action' => $link === null ? '' : '<a class="adm-btn adm-btn--secondary adm-btn--sm adm-attention__cta" href="'.e($link).'">'
                    .e(__('platform.dashboard.alerts.view')).'<i class="bi bi-arrow-right" aria-hidden="true"></i></a>',
            ]);
        }

        return LegacyView::render('platform/modules/dashboard/alerts', [
            'count' => $count > 0 ? '<span class="adm-count">'.$count.'</span>' : '',
            'items' => $count > 0
                ? '<ul class="adm-attention">'.$items.'</ul>'
                : '<p class="adm-attention__clear"><i class="bi bi-check-circle-fill" aria-hidden="true"></i>'
                    .'<span><strong>'.e(__('platform.dashboard.alerts.empty_title')).'</strong> '.e(__('platform.dashboard.alerts.empty_text')).'</span></p>',
        ]);
    }

    /** Link para a lista filtrada de outra tela da gestão; null enquanto a tela (etapas 3–6) não existir ou o papel não puder vê-la. */
    private function listLink(string $routeName, array $query = []): ?string
    {
        $ability = str_replace('.index', '.view', $routeName);

        return Route::has($routeName) && Gate::allows($ability) ? route($routeName, $query) : null;
    }

    /**
     * @param  array{current: float, previous: float, change: int|null, currency: string, daily: list<array{date: Carbon, amount: float}>}  $revenue
     */
    private function chart(array $revenue): string
    {
        $max = max(array_column($revenue['daily'], 'amount') ?: [0]);
        $format = __('common.date_format');
        $bars = '';

        foreach ($revenue['daily'] as $day) {
            $height = $max > 0 ? round($day['amount'] * 100 / $max, 2) : 0;
            $label = $day['date']->translatedFormat($format).': '.Money::format($day['amount'], $revenue['currency']);
            $bars .= '<li class="adm-bars__item" title="'.e($label).'">'
                .'<span class="adm-bars__bar'.($day['amount'] > 0 ? '' : ' is-empty').'" style="--bar: '.$height.'%"></span>'
                .'<span class="adm-sr-only">'.e($label).'</span></li>';
        }

        $first = $revenue['daily'][0]['date'] ?? null;
        $last = $revenue['daily'][count($revenue['daily']) - 1]['date'] ?? null;

        return LegacyView::render('platform/modules/dashboard/chart', [
            'total' => e(Money::format($revenue['current'], $revenue['currency'])),
            'bars' => $bars,
            'count' => count($revenue['daily']),
            'from' => e($first?->translatedFormat($format) ?? ''),
            'to' => e($last?->translatedFormat($format) ?? ''),
        ]);
    }

    /**
     * @param  list<array{transaction: Transaction, raffle: Raffle|null, owner: Customer|null, amount: float}>  $releases
     */
    private function latestReleases(array $releases, bool $canFinance): string
    {
        $rows = '';
        foreach ($releases as $release) {
            $rows .= '<tr>'
                .'<td data-label="'.e(__('platform.dashboard.latest_releases.raffle')).'"><strong>'.e($release['raffle']?->title ?? __('platform.dashboard.removed')).'</strong>'
                .'<span class="adm-cell-sub">'.e($release['owner']?->name ?? '').'</span></td>'
                .'<td data-label="'.e(__('platform.dashboard.latest_releases.date')).'">'.e($release['transaction']->created_at?->translatedFormat(__('common.datetime_format')) ?? '').'</td>'
                .($canFinance ? '<td class="is-num" data-label="'.e(__('platform.dashboard.latest_releases.fee')).'">'.e(Money::format($release['amount'], PlatformSetting::FEE_CURRENCY)).'</td>' : '')
                .'</tr>';
        }

        return LegacyView::render('platform/modules/dashboard/latest', [
            'id' => 'adm-latest-releases',
            'icon' => 'bi-unlock',
            'title' => e(__('platform.dashboard.latest_releases.title')),
            'link' => $this->sectionLink('platform.raffles.index'),
            'body' => $rows === ''
                ? '<p class="adm-muted-note">'.e(__('platform.dashboard.latest_releases.empty')).'</p>'
                : '<table class="adm-table adm-table--compact adm-table--stack"><thead><tr>'
                    .'<th scope="col">'.e(__('platform.dashboard.latest_releases.raffle')).'</th>'
                    .'<th scope="col">'.e(__('platform.dashboard.latest_releases.date')).'</th>'
                    .($canFinance ? '<th scope="col" class="is-num">'.e(__('platform.dashboard.latest_releases.fee')).'</th>' : '')
                    .'</tr></thead><tbody>'.$rows.'</tbody></table>',
        ]);
    }

    /** @param  Collection<int, Customer>  $owners */
    private function latestOwners(Collection $owners): string
    {
        $items = '';
        foreach ($owners as $owner) {
            $contact = PersonalData::maskEmail($owner->email) ?: PersonalData::maskPhone($owner->phone);
            $mp = match (true) {
                $owner->getAttribute('mp_error_at') !== null => AdminUi::badge('rejected', __('platform.dashboard.latest_owners.mp_error')),
                (int) $owner->getAttribute('mp_connected') === 1 => AdminUi::badge('paid', __('platform.dashboard.latest_owners.mp_connected')),
                default => AdminUi::badge('expired', __('platform.dashboard.latest_owners.mp_none')),
            };

            $items .= '<li class="adm-owner-item">'
                .'<div class="adm-owner-item__text"><strong>'.e($owner->name).'</strong>'
                .'<span class="adm-cell-sub">'.e($contact).'</span>'
                .'<span class="adm-cell-sub">'.e(trans_choice('platform.dashboard.latest_owners.raffles', (int) $owner->raffles_count, ['count' => (int) $owner->raffles_count]))
                .' · '.e($owner->created_at?->translatedFormat(__('common.date_format')) ?? '').'</span></div>'
                .$mp.'</li>';
        }

        return LegacyView::render('platform/modules/dashboard/latest', [
            'id' => 'adm-latest-owners',
            'icon' => 'bi-people',
            'title' => e(__('platform.dashboard.latest_owners.title')),
            'link' => $this->sectionLink('platform.customers.index'),
            'body' => $items === ''
                ? '<p class="adm-muted-note">'.e(__('platform.dashboard.latest_owners.empty')).'</p>'
                : '<ul class="adm-owner-list">'.$items.'</ul>',
        ]);
    }

    private function sectionLink(string $routeName): string
    {
        $link = $this->listLink($routeName);

        return $link === null ? '' : '<a class="adm-section-head__link" href="'.e($link).'">'.e(__('platform.dashboard.view_all')).'</a>';
    }
}
