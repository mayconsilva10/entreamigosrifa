<?php

namespace App\Http\Controllers\Platform;

use App\Models\NumberPayment;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\MercadoPago;
use App\Services\Platform\CustomerImpersonation;
use App\Services\Platform\PlatformRaffleActions;
use App\Services\Platform\PlatformRaffleDetail;
use App\Services\Platform\PlatformRaffleList;
use App\Services\PlatformAudit;
use App\Support\AdminUi;
use App\Support\LegacyView;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Rifas da plataforma na gestão: lista (busca, chips com contagem, ordenação), detalhe (mapa resumido dos números,
 * pagamentos, tarifas, ganhadores, auditoria) e ações auditadas: suspender/reativar, liberar manualmente,
 * forçar finalização e excluir (só sem dinheiro recebido).
 */
class RaffleController extends PlatformController
{
    private const REASON_MAX = 500;

    public function index(Request $request, PlatformRaffleList $list): string
    {
        $canPayments = Gate::allows('platform.payments.view');
        $result = $list->search($request->query());
        $filters = array_filter([
            'status' => $result['status'],
            'stale' => $result['stale'] > 0 ? (string) $result['stale'] : '',
            'q' => $result['q'],
            'sort' => $result['sort'] === 'recent' ? '' : $result['sort'],
        ], fn ($value) => $value !== '');

        $rows = '';
        foreach ($result['items'] as $raffle) {
            $rows .= $this->row($raffle, $canPayments);
        }

        $clear = '<a class="adm-btn adm-btn--secondary" href="'.e(route('platform.raffles.index')).'"><i class="bi bi-x-circle" aria-hidden="true"></i>'
            .e(__('platform.raffles.toolbar.clear')).'</a>';

        $body = match (true) {
            $rows !== '' => LegacyView::render('platform/modules/raffles/table', [
                'collected_head' => $canPayments ? '<th scope="col" class="is-num">'.e(__('platform.raffles.table.collected')).'</th>' : '',
                'rows' => $rows,
            ]),
            $result['counts']['all'] === 0 && $result['q'] === '' => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-ticket-detailed',
                'title' => e(__('platform.raffles.empty.none_title')),
                'text' => e(__('platform.raffles.empty.none_text')),
                'cta' => '',
            ]),
            default => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-search',
                'title' => e(__('platform.raffles.empty.filter_title')),
                'text' => self::text($result['q'] !== '' ? __('platform.raffles.empty.filter_query', ['q' => $result['q']]) : __('platform.raffles.empty.filter_text')),
                'cta' => $clear,
            ]),
        };

        $stale = $result['stale'] > 0
            ? LegacyView::render('admin/components/notice', [
                'tone' => 'pending',
                'role' => 'status',
                'icon' => 'bi-hourglass-split',
                'message' => e(trans_choice('platform.raffles.stale_filter', $result['stale'], ['days' => $result['stale']])),
            ])
            : '';

        $content = LegacyView::render('platform/modules/raffles/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('platform.nav.raffles')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('platform.raffles.subtitle')).'</p>',
                'actions' => '',
            ]),
            'notice' => $stale,
            'toolbar' => $this->toolbar($result, $filters, $clear),
            'body' => $body,
            'pagination' => $this->pagination(route('platform.raffles.index'), $filters, $result['total'], $result['page'], $result['per_page']),
        ]);

        return $this->panel(__('platform.nav.raffles'), $content, 'raffles');
    }

    public function show(int $raffle, PlatformRaffleDetail $detail): string
    {
        $model = $this->raffle($raffle);
        $canPayments = Gate::allows('platform.payments.view');
        $canFinance = Gate::allows('platform.finance.view');
        $data = $detail->load($model, $canPayments, $canFinance, Gate::allows('platform.audit.view'));
        $owner = $model->customer;

        $breadcrumb = '<nav class="adm-breadcrumb" aria-label="'.e(__('platform.raffles.detail.breadcrumb')).'">'
            .'<a href="'.e(route('platform.raffles.index')).'">'.e(__('platform.nav.raffles')).'</a>'
            .'<i class="bi bi-chevron-right" aria-hidden="true"></i><span aria-current="page">'.self::text($model->title).'</span></nav>';

        $actions = '<a class="adm-btn adm-btn--secondary" href="'.e(url('/share/'.$model->share_code)).'" target="_blank" rel="noopener noreferrer">'
            .'<i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>'.e(__('platform.raffles.detail.public_page')).'</a>';

        if ($owner && Gate::allows(CustomerImpersonation::ABILITY)) {
            $actions .= LegacyView::render('platform/modules/raffles/actions/impersonate', [
                'action' => e(route('platform.customers.impersonate', $owner->id)),
                'raffle' => $model->id,
            ]);
        }

        $content = LegacyView::render('platform/modules/raffles/show', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => $breadcrumb,
                'title' => self::text($model->title),
                'subtitle' => '<p class="adm-page-header__subtitle">'.$this->badges($model).' '
                    .e(__('platform.raffles.detail.code', ['id' => $model->id, 'code' => $model->share_code])).'</p>',
                'actions' => $actions,
            ]),
            'notice' => $this->suspendedNotice($model),
            'kpis' => $this->detailKpis($model, $data, $canPayments),
            'map' => $this->mapSection($model, $data['map']),
            'payments' => $data['payments'] === null ? '' : $this->paymentsSection($model, $data['payments'], $data['payment_counts']),
            'fees' => $data['fees'] === null ? '' : $this->feesSection($data['fees']),
            'winners' => $this->winnersSection($model),
            'audit' => $data['audit'] === null ? '' : $this->auditSection($data['audit']),
            'profile' => $this->profileCard($model),
            'manage' => $this->manageSection($model, $data['deletion_blocker']),
        ]);

        return $this->panel($model->title, $content, 'raffles');
    }

    public function suspend(Request $request, int $raffle, PlatformRaffleActions $actions): RedirectResponse
    {
        $model = $this->raffle($raffle);
        $reason = $this->reason($request, true);

        if ($reason === null) {
            return $this->back($model, 'danger', __('platform.raffles.flash.reason_required'));
        }

        if ($model->isSuspended()) {
            return $this->back($model, 'danger', __('platform.raffles.flash.already_suspended'));
        }

        $actions->suspend($model, $reason);

        return $this->back($model, 'success', __('platform.raffles.flash.suspended'));
    }

    public function reactivate(Request $request, int $raffle, PlatformRaffleActions $actions): RedirectResponse
    {
        $model = $this->raffle($raffle);

        if (! $model->isSuspended()) {
            return $this->back($model, 'danger', __('platform.raffles.flash.not_suspended'));
        }

        $actions->reactivate($model, (string) $this->reason($request, false));

        return $this->back($model, 'success', __('platform.raffles.flash.reactivated'));
    }

    public function release(Request $request, int $raffle, PlatformRaffleActions $actions): RedirectResponse
    {
        $model = $this->raffle($raffle);
        $reason = $this->reason($request, true);
        $kind = (string) $request->input('kind');
        $amount = str_replace(',', '.', trim((string) $request->input('amount')));

        if ($model->status !== Raffle::STATUS_AWAITING_PAYMENT) {
            return $this->back($model, 'danger', __('platform.raffles.flash.not_awaiting'));
        }

        if (! in_array($kind, [PlatformRaffleActions::KIND_COURTESY, PlatformRaffleActions::KIND_EXTERNAL], true)) {
            return $this->back($model, 'danger', __('platform.raffles.flash.kind_required'));
        }

        if ($kind === PlatformRaffleActions::KIND_EXTERNAL && (! is_numeric($amount) || (float) $amount <= 0 || (float) $amount > 1000000)) {
            return $this->back($model, 'danger', __('platform.raffles.flash.amount_required'));
        }

        if ($reason === null) {
            return $this->back($model, 'danger', __('platform.raffles.flash.reason_required'));
        }

        $actions->releaseManually($model, $kind, (float) $amount, $reason);

        return $this->back($model, 'success', __('platform.raffles.flash.released'));
    }

    public function finish(Request $request, int $raffle, PlatformRaffleActions $actions): RedirectResponse
    {
        $model = $this->raffle($raffle);
        $reason = $this->reason($request, true);

        if ($model->status === Raffle::STATUS_FINISHED) {
            return $this->back($model, 'danger', __('platform.raffles.flash.already_finished'));
        }

        if ($reason === null) {
            return $this->back($model, 'danger', __('platform.raffles.flash.reason_required'));
        }

        $actions->finish($model, $reason);

        return $this->back($model, 'success', __('platform.raffles.flash.finished'));
    }

    public function destroy(Request $request, int $raffle, PlatformRaffleActions $actions): RedirectResponse
    {
        $model = $this->raffle($raffle);
        $reason = $this->reason($request, true);

        if ($reason === null) {
            return $this->back($model, 'danger', __('platform.raffles.flash.reason_required'));
        }

        $blocker = $actions->delete($model, $reason);
        if ($blocker !== null) {
            return $this->back($model, 'danger', __('platform.raffles.delete.blocked.'.$blocker));
        }

        return redirect()->route('platform.raffles.index')->with('toast', ['success', __('platform.raffles.flash.deleted', ['title' => $model->title])]);
    }

    private function raffle(int $id): Raffle
    {
        return Raffle::query()->with('customer:id,name,email')->withNumberCounts()->findOrFail($id);
    }

    /** Motivo informado no formulário; null quando obrigatório e vazio. */
    private function reason(Request $request, bool $required): ?string
    {
        $reason = mb_substr(trim((string) $request->input('reason')), 0, self::REASON_MAX);

        return $required && mb_strlen($reason) < 3 ? null : $reason;
    }

    private function back(Raffle $raffle, string $type, string $message): RedirectResponse
    {
        return redirect()->route('platform.raffles.show', $raffle->id)->with('toast', [$type, $message]);
    }

    /** Texto do usuário escapado e sem "{{" (não pode virar variável de outra view do LegacyView). */
    private static function text(?string $value): string
    {
        return str_replace('{{', '{&#123;', e((string) $value));
    }

    /**
     * @param  array{status: string, stale: int, q: string, sort: string, chip: string, counts: array<string, int>}  $result
     * @param  array<string, string>  $filters
     */
    private function toolbar(array $result, array $filters, string $clear): string
    {
        $keep = array_intersect_key($filters, array_flip(['q', 'sort']));

        $chips = '';
        foreach (PlatformRaffleList::CHIPS as $key) {
            $active = $result['chip'] === $key;
            $query = array_merge($keep, $key === 'all' ? [] : ['status' => $key]);
            $tone = in_array($key, ['suspended', 'overdue'], true) && $result['counts'][$key] > 0 ? ' adm-chip__count--danger' : '';

            $chips .= '<a class="adm-chip'.($active ? ' is-active' : '').'" href="'.e(route('platform.raffles.index', $query)).'"'
                .($active ? ' aria-current="true"' : '').'>'
                .e(__('platform.raffles.chips.'.$key))
                .'<span class="adm-chip__count'.$tone.'">'.AdminUi::integer($result['counts'][$key]).'</span></a>';
        }

        $sorts = '';
        foreach (PlatformRaffleList::SORTS as $sort) {
            $sorts .= '<option value="'.$sort.'"'.($result['sort'] === $sort ? ' selected' : '').'>'.e(__('platform.raffles.toolbar.sort_'.$sort)).'</option>';
        }

        $hidden = '';
        foreach (['status', 'stale'] as $field) {
            if (isset($filters[$field])) {
                $hidden .= '<input type="hidden" name="'.$field.'" value="'.e($filters[$field]).'">';
            }
        }

        return LegacyView::render('admin/components/table_toolbar', [
            'action' => e(route('platform.raffles.index')),
            'search_label' => e(__('platform.raffles.toolbar.search_label')),
            'search_placeholder' => e(__('platform.raffles.toolbar.search_placeholder')),
            'submit' => e(__('platform.raffles.toolbar.submit')),
            'q' => e($result['q']),
            'autofocus' => $result['q'] !== '' ? 'autofocus' : '',
            'hidden' => $hidden,
            'chips_label' => e(__('platform.raffles.toolbar.filters')),
            'chips' => $chips,
            'sort_label' => e(__('platform.raffles.toolbar.sort')),
            'sorts' => $sorts,
            'clear' => $result['status'] !== '' || $result['q'] !== '' ? $clear : '',
        ]);
    }

    private function row(Raffle $raffle, bool $canPayments): string
    {
        $link = e(route('platform.raffles.show', $raffle->id));
        $counts = $raffle->numberCounts();
        $total = max(1, (int) $raffle->total_numbers);
        $free = max(0, (int) $raffle->total_numbers - $counts['paid'] - $counts['reserved']);
        $owner = $raffle->customer;
        $barLabel = e(__('platform.raffles.table.bar_label', [
            'paid' => AdminUi::integer($counts['paid']),
            'reserved' => AdminUi::integer($counts['reserved']),
            'free' => AdminUi::integer($free),
        ]));

        $cells = '<td data-label="'.e(__('platform.raffles.table.raffle')).'"><a class="adm-rl__link" href="'.$link.'"><strong>'.self::text($raffle->title).'</strong></a>'
            .'<span class="adm-cell-sub">#'.$raffle->id.' · '.e($raffle->share_code).'</span></td>'
            .'<td data-label="'.e(__('platform.raffles.table.owner')).'">'
            .($owner ? '<a href="'.e(route('platform.customers.show', $owner->id)).'">'.self::text($owner->name).'</a>' : '—').'</td>'
            .'<td class="is-num" data-label="'.e(__('platform.raffles.table.price')).'">'.e($raffle->formatMoney((float) $raffle->number_price))
            .'<span class="adm-cell-sub">'.e(strtoupper($raffle->currency ?: (string) config('rifa.default_currency'))).'</span></td>'
            .'<td class="adm-rl__sold" data-label="'.e(__('platform.raffles.table.sold')).'">'
            .'<span class="adm-num"><strong>'.AdminUi::integer($counts['paid']).'</strong> / '.AdminUi::integer($counts['reserved']).' / '.AdminUi::integer((int) $raffle->total_numbers).'</span>'
            .'<span class="adm-stackbar adm-stackbar--mini" role="img" aria-label="'.$barLabel.'">'
            .'<span class="adm-stackbar__seg adm-stackbar__seg--paid" style="width: '.round($counts['paid'] * 100 / $total, 2).'%"></span>'
            .'<span class="adm-stackbar__seg adm-stackbar__seg--reserved" style="width: '.round($counts['reserved'] * 100 / $total, 2).'%"></span>'
            .'</span></td>'
            .($canPayments ? '<td class="is-num" data-label="'.e(__('platform.raffles.table.collected')).'">'.e($raffle->formatMoney($counts['paid'] * (float) $raffle->number_price)).'</td>' : '')
            .'<td data-label="'.e(__('platform.raffles.table.draw')).'">'.$this->drawCell($raffle).'</td>'
            .'<td data-label="'.e(__('platform.raffles.table.status')).'">'.$this->badges($raffle).'</td>';

        return '<tr>'.$cells.'</tr>';
    }

    private function drawCell(Raffle $raffle): string
    {
        if (! $raffle->draw_date) {
            return e(__('platform.raffles.table.no_date'));
        }

        $overdue = $raffle->status !== Raffle::STATUS_FINISHED && $raffle->draw_date->isPast();

        return '<span class="adm-num">'.e($raffle->draw_date->translatedFormat(__('common.datetime_format'))).'</span>'
            .($overdue ? '<span class="adm-cell-sub">'.AdminUi::badge('expired', __('platform.raffles.table.overdue')).'</span>' : '');
    }

    /** Status + "Suspensa" quando a gestão suspendeu. */
    private function badges(Raffle $raffle): string
    {
        $status = AdminUi::badge(AdminUi::raffleStatus((int) $raffle->status, $raffle->winnersList() !== []));

        return $raffle->isSuspended() ? $status.' '.AdminUi::badge('suspended') : $status;
    }

    private function suspendedNotice(Raffle $raffle): string
    {
        if (! $raffle->isSuspended()) {
            return '';
        }

        return LegacyView::render('admin/components/notice', [
            'tone' => 'danger',
            'role' => 'status',
            'icon' => 'bi-pause-circle-fill',
            'message' => self::text(__('platform.raffles.detail.suspended_notice', [
                'date' => $raffle->suspended_at->translatedFormat(__('common.datetime_format')),
                'reason' => (string) $raffle->suspended_reason,
            ])),
        ]);
    }

    /**
     * @param  array{counts: array{paid: int, reserved: int, free: int, total: int}}  $data
     */
    private function detailKpis(Raffle $raffle, array $data, bool $canPayments): string
    {
        $counts = $data['counts'];
        $kpis = AdminUi::kpi([
            'label' => e(__('platform.raffles.detail.kpi.sold')),
            'value' => AdminUi::integer($counts['paid']),
            'raw' => $counts['paid'],
            'icon' => 'bi-check-circle',
            'hint' => e(__('platform.raffles.detail.kpi.of_total', ['total' => AdminUi::integer($counts['total'])])),
        ]).AdminUi::kpi([
            'label' => e(__('platform.raffles.detail.kpi.reserved')),
            'value' => AdminUi::integer($counts['reserved']),
            'raw' => $counts['reserved'],
            'icon' => 'bi-hourglass-split',
        ]).AdminUi::kpi([
            'label' => e(__('platform.raffles.detail.kpi.free')),
            'value' => AdminUi::integer($counts['free']),
            'raw' => $counts['free'],
            'icon' => 'bi-circle',
        ]);

        if ($canPayments) {
            $collected = $counts['paid'] * (float) $raffle->number_price;
            $kpis .= AdminUi::kpi([
                'label' => e(__('platform.raffles.detail.kpi.collected')),
                'value' => e($raffle->formatMoney($collected)),
                'raw' => $collected,
                'format' => 'money',
                'currency' => strtoupper($raffle->currency ?: (string) config('rifa.default_currency')),
                'icon' => 'bi-graph-up-arrow',
                'hint' => e(__('platform.raffles.detail.kpi.collected_hint')),
            ]);
        }

        return '<section class="adm-kpis" aria-label="'.e(__('platform.raffles.detail.kpi.region')).'">'.$kpis.'</section>';
    }

    private function card(string $id, string $icon, string $title, string $body, string $link = ''): string
    {
        return LegacyView::render('platform/modules/dashboard/latest', [
            'id' => $id,
            'icon' => $icon,
            'title' => e($title),
            'link' => $link,
            'body' => $body,
        ]);
    }

    /** @param  array<string, string>  $items  chave (rótulo em platform.raffles.detail.profile.{chave}) => HTML já escapado */
    private function definitionList(array $items): string
    {
        $rows = '';
        foreach ($items as $key => $value) {
            $rows .= '<div class="adm-dl__row"><dt>'.e(__('platform.raffles.detail.profile.'.$key)).'</dt><dd>'.$value.'</dd></div>';
        }

        return '<dl class="adm-dl">'.$rows.'</dl>';
    }

    private function profileCard(Raffle $raffle): string
    {
        $datetime = __('common.datetime_format');
        $owner = $raffle->customer;

        $items = [
            'owner' => $owner ? '<a href="'.e(route('platform.customers.show', $owner->id)).'">'.self::text($owner->name).'</a>' : '—',
            'price' => e($raffle->formatMoney((float) $raffle->number_price)),
            'currency' => e(strtoupper($raffle->currency ?: (string) config('rifa.default_currency'))),
            'total' => AdminUi::integer((int) $raffle->total_numbers),
            'draw' => $this->drawCell($raffle),
            'created' => e($raffle->created_at?->translatedFormat($datetime) ?? '—'),
        ];

        if ($raffle->isSuspended()) {
            $items['suspended_at'] = e($raffle->suspended_at->translatedFormat($datetime));
            $items['suspended_reason'] = self::text($raffle->suspended_reason);
        }

        return $this->card('adm-raffle-profile', 'bi-info-circle', __('platform.raffles.detail.profile.title'), $this->definitionList($items));
    }

    /** @param  list<array{from: int, to: int, paid: int, reserved: int, free: int}>  $map */
    private function mapSection(Raffle $raffle, array $map): string
    {
        $groupSize = $map === [] ? 1 : $map[0]['to'] - $map[0]['from'] + 1;
        $totals = ['paid' => 0, 'reserved' => 0, 'free' => 0];
        $cells = '';
        foreach ($map as $segment) {
            $size = max(1, $segment['to'] - $segment['from'] + 1);
            foreach ($totals as $key => $count) {
                $totals[$key] = $count + $segment[$key];
            }
            $state = match (true) {
                $segment['paid'] === $size => 'paid',
                $segment['free'] === $size => 'free',
                $segment['paid'] >= $segment['reserved'] && $segment['paid'] > 0 => 'mixed-paid',
                default => 'mixed-reserved',
            };
            $range = $segment['from'] === $segment['to']
                ? $raffle->label($segment['from'])
                : $raffle->label($segment['from']).'–'.$raffle->label($segment['to']);
            $label = e(__('platform.raffles.detail.map.cell', [
                'range' => $range,
                'paid' => AdminUi::integer($segment['paid']),
                'reserved' => AdminUi::integer($segment['reserved']),
                'free' => AdminUi::integer($segment['free']),
            ]));

            $bar = $size > 1
                ? '<span class="adm-numap__bar" aria-hidden="true">'
                    .'<span class="adm-numap__bar-paid" style="width: '.round($segment['paid'] * 100 / $size, 2).'%"></span>'
                    .'<span class="adm-numap__bar-reserved" style="width: '.round($segment['reserved'] * 100 / $size, 2).'%"></span>'
                    .'</span>'
                : '';

            $cells .= '<li class="adm-numap__cell adm-numap__cell--'.$state.'" title="'.$label.'">'
                .'<span class="adm-numap__label" aria-hidden="true">'.e($range).'</span>'
                .$bar
                .'<span class="visually-hidden">'.$label.'</span></li>';
        }

        $legend = '<p class="adm-numap__legend">'
            .'<span><i class="adm-numap__dot adm-numap__cell--paid" aria-hidden="true"></i>'.e(__('platform.raffles.detail.map.paid')).' <strong>'.AdminUi::integer($totals['paid']).'</strong></span>'
            .'<span><i class="adm-numap__dot adm-numap__cell--mixed-reserved" aria-hidden="true"></i>'.e(__('platform.raffles.detail.map.reserved')).' <strong>'.AdminUi::integer($totals['reserved']).'</strong></span>'
            .'<span><i class="adm-numap__dot adm-numap__cell--free" aria-hidden="true"></i>'.e(__('platform.raffles.detail.map.free')).' <strong>'.AdminUi::integer($totals['free']).'</strong></span>'
            .($groupSize > 1
                ? '<span class="adm-cell-sub">'.e(trans_choice('platform.raffles.detail.map.scale', $groupSize, ['count' => AdminUi::integer($groupSize)])).'</span>'
                : '')
            .'</p>';

        return $this->card('adm-raffle-map', 'bi-grid-3x3-gap', __('platform.raffles.detail.map.title'), $cells === ''
            ? '<p class="adm-muted-note">'.e(__('platform.raffles.detail.map.empty')).'</p>'
            : '<ol class="adm-numap'.($groupSize > 1 ? ' adm-numap--ranges' : '').'" aria-label="'.e(__('platform.raffles.detail.map.title')).'">'.$cells.'</ol>'.$legend);
    }

    /**
     * @param  Collection<int, NumberPayment>  $payments
     * @param  array{approved: int, pending: int, issues: int}  $counts
     */
    private function paymentsSection(Raffle $raffle, Collection $payments, array $counts): string
    {
        $rows = '';
        foreach ($payments as $payment) {
            $issue = $payment->issue && $payment->issue_resolved_at === null ? ' '.AdminUi::badge('rejected', __('platform.raffles.detail.payments.issue')) : '';
            $rows .= '<tr>'
                .'<td data-label="'.e(__('platform.raffles.detail.payments.buyer')).'"><strong>'.self::text($payment->customer?->name ?? '—').'</strong>'
                .'<span class="adm-cell-sub">'.e(__('platform.raffles.detail.payments.method.'.($payment->method === NumberPayment::METHOD_CHECKOUT_PRO ? 'checkout_pro' : 'pix'))).' · '
                .e(trans_choice('platform.raffles.detail.payments.numbers', count((array) $payment->numbers), ['count' => count((array) $payment->numbers)])).'</span></td>'
                .'<td data-label="'.e(__('platform.raffles.detail.payments.status')).'">'.AdminUi::badge(AdminUi::paymentStatus((string) $payment->status)).$issue.'</td>'
                .'<td class="is-num" data-label="'.e(__('platform.raffles.detail.payments.amount')).'">'.e(Money::format((float) $payment->amount, NumberPayment::CURRENCY)).'</td>'
                .'<td data-label="'.e(__('platform.raffles.detail.payments.date')).'">'.e($payment->created_at?->translatedFormat(__('common.datetime_format')) ?? '').'</td>'
                .'</tr>';
        }

        $summary = '<p class="adm-cell-sub">'.e(__('platform.raffles.detail.payments.summary', [
            'approved' => AdminUi::integer($counts['approved']),
            'pending' => AdminUi::integer($counts['pending']),
            'issues' => AdminUi::integer($counts['issues']),
        ])).'</p>';

        $link = '<a class="adm-section-head__link" href="'.e(route('platform.payments.index', ['raffle' => $raffle->id])).'">'.e(__('platform.dashboard.view_all')).'</a>';

        return $this->card('adm-raffle-payments', 'bi-credit-card', __('platform.raffles.detail.payments.title'), $rows === ''
            ? '<p class="adm-muted-note">'.e(__('platform.raffles.detail.payments.empty')).'</p>'
            : $summary.'<table class="adm-table adm-table--compact adm-table--stack"><thead><tr>'
                .'<th scope="col">'.e(__('platform.raffles.detail.payments.buyer')).'</th>'
                .'<th scope="col">'.e(__('platform.raffles.detail.payments.status')).'</th>'
                .'<th scope="col" class="is-num">'.e(__('platform.raffles.detail.payments.amount')).'</th>'
                .'<th scope="col">'.e(__('platform.raffles.detail.payments.date')).'</th>'
                .'</tr></thead><tbody>'.$rows.'</tbody></table>', $rows === '' ? '' : $link);
    }

    /** @param  list<array{transaction: Transaction, amount: float}>  $fees */
    private function feesSection(array $fees): string
    {
        $rows = '';
        foreach ($fees as $fee) {
            $transaction = $fee['transaction'];
            $manual = $transaction->gateway === PlatformRaffleActions::GATEWAY_MANUAL;
            $kind = $manual ? (string) data_get(json_decode((string) $transaction->payload, true), 'kind') : '';
            $origin = $manual ? PlatformRaffleActions::kindLabel($kind) : (string) $transaction->gateway;
            $status = $transaction->status === 'approved' ? 'paid' : 'pending';

            $rows .= '<tr>'
                .'<td data-label="'.e(__('platform.raffles.detail.fees.origin')).'"><a href="'.e(route('platform.finance.show', $transaction->id)).'"><strong>'.e($origin ?: '—').'</strong></a>'
                .($manual ? '<span class="adm-cell-sub">'.e(__('platform.raffles.detail.fees.manual')).'</span>' : '').'</td>'
                .'<td data-label="'.e(__('platform.raffles.detail.fees.status')).'">'.AdminUi::badge($status, (string) $transaction->status).'</td>'
                .'<td data-label="'.e(__('platform.raffles.detail.fees.date')).'">'.e($transaction->created_at?->translatedFormat(__('common.datetime_format')) ?? '').'</td>'
                .'<td class="is-num" data-label="'.e(__('platform.raffles.detail.fees.amount')).'">'.e(Money::format($fee['amount'], PlatformSetting::FEE_CURRENCY)).'</td>'
                .'</tr>';
        }

        return $this->card('adm-raffle-fees', 'bi-cash-coin', __('platform.raffles.detail.fees.title'), $rows === ''
            ? '<p class="adm-muted-note">'.e(__('platform.raffles.detail.fees.empty')).'</p>'
            : '<table class="adm-table adm-table--compact adm-table--stack"><thead><tr>'
                .'<th scope="col">'.e(__('platform.raffles.detail.fees.origin')).'</th>'
                .'<th scope="col">'.e(__('platform.raffles.detail.fees.status')).'</th>'
                .'<th scope="col">'.e(__('platform.raffles.detail.fees.date')).'</th>'
                .'<th scope="col" class="is-num">'.e(__('platform.raffles.detail.fees.amount')).'</th>'
                .'</tr></thead><tbody>'.$rows.'</tbody></table>');
    }

    /** Ganhadores (nome; contato fica só no /admin do dono). */
    private function winnersSection(Raffle $raffle): string
    {
        $items = '';
        foreach ($raffle->winnersList() as $winner) {
            $items .= '<li class="adm-timeline__item">'
                .'<span class="adm-timeline__icon" aria-hidden="true"><i class="bi bi-trophy-fill"></i></span>'
                .'<div class="adm-timeline__body"><p class="adm-timeline__text"><strong class="adm-num">'.e($raffle->label((int) ($winner->number ?? 0))).'</strong> · '
                .self::text(($winner->name ?? '') ?: __('platform.raffles.detail.winners.no_name'))
                .(($winner->prize ?? '') !== '' ? ' · '.self::text((string) $winner->prize) : '').'</p></div></li>';
        }

        return $this->card('adm-raffle-winners', 'bi-trophy', __('platform.raffles.detail.winners.title'), $items === ''
            ? '<p class="adm-muted-note">'.e(__('platform.raffles.detail.winners.empty')).'</p>'
            : '<ol class="adm-timeline">'.$items.'</ol>');
    }

    /** @param  Collection<int, PlatformAuditLog>  $logs */
    private function auditSection(Collection $logs): string
    {
        $items = '';
        foreach ($logs as $log) {
            $label = PlatformAudit::label($log->action);
            $reason = data_get($log->changes, 'after.reason') ?? data_get($log->changes, 'reason');
            $note = is_string($reason) && $reason !== '' ? '<span class="adm-cell-sub">'.self::text(__('platform.customers.detail.audit.reason', ['reason' => $reason])).'</span>' : '';

            $items .= '<li class="adm-timeline__item">'
                .'<span class="adm-timeline__icon" aria-hidden="true"><i class="bi bi-clock-history"></i></span>'
                .'<div class="adm-timeline__body">'
                .'<p class="adm-timeline__text"><strong>'.e($label).'</strong> · '.self::text($log->admin?->name ?? __('platform.customers.detail.audit.system')).'</p>'
                .$note
                .'<time class="adm-timeline__date adm-num" datetime="'.e($log->created_at?->toIso8601String() ?? '').'">'.e($log->created_at?->translatedFormat(__('common.datetime_format')) ?? '').'</time>'
                .'</div></li>';
        }

        return $this->card('adm-raffle-audit', 'bi-clock-history', __('platform.raffles.detail.audit.title'), $items === ''
            ? '<p class="adm-muted-note">'.e(__('platform.raffles.detail.audit.empty')).'</p>'
            : '<ol class="adm-timeline">'.$items.'</ol>');
    }

    /** Formulários conforme o papel: suspender/reativar e finalizar (raffles.manage), liberar (finance.manage), excluir (raffles.delete). */
    private function manageSection(Raffle $raffle, ?string $deletionBlocker): string
    {
        $forms = '';

        if (Gate::allows('platform.finance.manage') && $raffle->status === Raffle::STATUS_AWAITING_PAYMENT) {
            $forms .= LegacyView::render('platform/modules/raffles/actions/release', [
                'action' => e(route('platform.raffles.release', $raffle->id)),
                'fee' => e(Money::format(MercadoPago::releaseAmount($raffle), PlatformSetting::FEE_CURRENCY)),
            ]);
        }

        if (Gate::allows('platform.raffles.manage')) {
            $forms .= $raffle->isSuspended()
                ? LegacyView::render('platform/modules/raffles/actions/reactivate', ['action' => e(route('platform.raffles.reactivate', $raffle->id))])
                : LegacyView::render('platform/modules/raffles/actions/suspend', ['action' => e(route('platform.raffles.suspend', $raffle->id))]);

            if ($raffle->status !== Raffle::STATUS_FINISHED) {
                $forms .= LegacyView::render('platform/modules/raffles/actions/finish', ['action' => e(route('platform.raffles.finish', $raffle->id))]);
            }
        }

        if (Gate::allows('platform.raffles.delete')) {
            $forms .= $deletionBlocker === null
                ? LegacyView::render('platform/modules/raffles/actions/delete', ['action' => e(route('platform.raffles.destroy', $raffle->id))])
                : LegacyView::render('platform/modules/raffles/actions/delete_blocked', ['reason' => e(__('platform.raffles.delete.blocked.'.$deletionBlocker))]);
        }

        return $forms === '' ? '' : $this->card('adm-raffle-actions', 'bi-shield-lock', __('platform.raffles.detail.manage.title'), '<div class="adm-actions-list">'.$forms.'</div>');
    }
}
