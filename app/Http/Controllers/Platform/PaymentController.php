<?php

namespace App\Http\Controllers\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformAuditLog;
use App\Models\Raffle;
use App\Services\AdminRafflePayments;
use App\Services\Gateways\PaymentGateways;
use App\Services\Platform\PlatformPaymentActions;
use App\Services\Platform\PlatformPayments;
use App\Services\PlatformAudit;
use App\Support\AdminUi;
use App\Support\LegacyView;
use App\Support\Money;
use App\Support\PersonalData;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Pagamentos de números de todos os donos: lista com chips/filtros, fila "Precisa de atenção" (ocorrências em aberto,
 * da mais antiga), detalhe com a explicação da ocorrência, sincronizar agora e marcar como resolvida.
 * Sem reembolso: o dinheiro está na conta do dono no gateway; a gestão só orienta.
 */
class PaymentController extends PlatformController
{
    private const REASON_MAX = 500;

    /** @var array<string, string> rótulo de cada gateway (cache por requisição) */
    private array $gatewayLabels = [];

    public function __construct(private PaymentGateways $gateways, private AdminRafflePayments $adminPayments) {}

    public function index(Request $request, PlatformPayments $payments): string
    {
        $result = $payments->search($request->query());
        $filters = array_filter($result['filters'], fn ($value) => $value !== '');
        $queue = $result['chip'] === 'issue';

        $rows = '';
        foreach ($result['items'] as $payment) {
            $rows .= $this->row($payment, $queue);
        }

        $clear = '<a class="adm-btn adm-btn--secondary" href="'.e(route('platform.payments.index')).'"><i class="bi bi-x-circle" aria-hidden="true"></i>'
            .e(__('platform.payments.toolbar.clear')).'</a>';

        $body = match (true) {
            $rows !== '' => LegacyView::render('platform/modules/payments/table', ['rows' => $rows]),
            $queue && array_diff_key($filters, ['status' => true]) === [] => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-check2-circle',
                'title' => e(__('platform.payments.empty.queue_title')),
                'text' => e(__('platform.payments.empty.queue_text')),
                'cta' => '',
            ]),
            $result['counts']['all'] === 0 && $filters === [] => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-credit-card',
                'title' => e(__('platform.payments.empty.none_title')),
                'text' => e(__('platform.payments.empty.none_text')),
                'cta' => '',
            ]),
            default => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-search',
                'title' => e(__('platform.payments.empty.filter_title')),
                'text' => e(__('platform.payments.empty.filter_text')),
                'cta' => $clear,
            ]),
        };

        $notice = '';
        if ($queue) {
            $notice = LegacyView::render('admin/components/notice', [
                'tone' => 'pending',
                'role' => 'note',
                'icon' => 'bi-info-circle-fill',
                'message' => e(__('platform.payments.queue_note')),
            ]);
        } elseif (isset($filters['days'])) {
            $notice = LegacyView::render('admin/components/notice', [
                'tone' => 'pending',
                'role' => 'note',
                'icon' => 'bi-clock-history',
                'message' => e(trans_choice('platform.payments.stale_note', (int) $filters['days'], ['days' => (int) $filters['days']])),
            ]);
        }

        $content = LegacyView::render('platform/modules/payments/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('platform.nav.payments')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('platform.payments.subtitle')).'</p>',
                'actions' => '',
            ]),
            'notice' => $notice,
            'toolbar' => $this->toolbar($result, $filters, $clear, $payments->gatewayKeys()),
            'body' => $body,
            'pagination' => $this->pagination(route('platform.payments.index'), $filters, $result['total'], $result['page'], $result['per_page']),
        ]);

        return $this->panel(__('platform.nav.payments'), $content, 'payments');
    }

    public function show(int $payment, PlatformPaymentActions $actions): string
    {
        $model = $this->payment($payment);

        $breadcrumb = '<nav class="adm-breadcrumb" aria-label="'.e(__('platform.raffles.detail.breadcrumb')).'">'
            .'<a href="'.e(route('platform.payments.index')).'">'.e(__('platform.nav.payments')).'</a>'
            .'<i class="bi bi-chevron-right" aria-hidden="true"></i><span aria-current="page">#'.$model->id.'</span></nav>';

        $content = LegacyView::render('platform/modules/payments/show', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => $breadcrumb,
                'title' => e(__('platform.payments.detail.title', ['id' => $model->id])),
                'subtitle' => '<p class="adm-page-header__subtitle">'.$this->statusBadges($model).' '
                    .e(Money::format((float) $model->amount, NumberPayment::CURRENCY)).'</p>',
                'actions' => '',
            ]),
            'issue' => $model->hasIssue() ? $this->issueSection($model) : '',
            'summary' => $this->card('adm-payment-summary', 'bi-receipt', __('platform.payments.detail.summary'), $this->summary($model)),
            'parties' => $this->card('adm-payment-parties', 'bi-people', __('platform.payments.detail.parties'), $this->parties($model)),
            'audit' => Gate::allows('platform.audit.view') ? $this->auditSection($model) : '',
            'manage' => $this->manageSection($model, $actions),
        ]);

        return $this->panel(__('platform.payments.detail.title', ['id' => $model->id]), $content, 'payments');
    }

    public function sync(int $payment, PlatformPaymentActions $actions): RedirectResponse
    {
        $model = $this->payment($payment);
        $result = $actions->sync($model);
        $type = in_array($result, [PlatformPaymentActions::SYNC_NOT_CHECKABLE, PlatformPaymentActions::SYNC_OTHER_ACCOUNT], true) ? 'danger' : 'success';

        return $this->back($model, $type, __('platform.payments.flash.sync_'.$result, [
            'status' => __('admin.status.'.AdminUi::paymentStatus((string) $model->fresh()?->status)),
        ]));
    }

    public function resolve(Request $request, int $payment, PlatformPaymentActions $actions): RedirectResponse
    {
        $model = $this->payment($payment);
        $reason = mb_substr(trim((string) $request->input('reason')), 0, self::REASON_MAX);

        if (! $model->hasOpenIssue()) {
            return $this->back($model, 'danger', __('platform.payments.flash.not_open'));
        }

        if (mb_strlen($reason) < 3) {
            return $this->back($model, 'danger', __('platform.raffles.flash.reason_required'));
        }

        return $actions->resolve($model, $reason)
            ? $this->back($model, 'success', __('platform.payments.flash.resolved'))
            : $this->back($model, 'danger', __('platform.payments.flash.not_open'));
    }

    private function payment(int $id): NumberPayment
    {
        return NumberPayment::query()
            ->with(['raffle:id,customer_id,title,share_code,status,suspended_at,total_numbers', 'raffle.customer', 'customer:id,name,email,phone'])
            ->findOrFail($id);
    }

    private function back(NumberPayment $payment, string $type, string $message): RedirectResponse
    {
        return redirect()->route('platform.payments.show', $payment->id)->with('toast', [$type, $message]);
    }

    /** Texto do usuário escapado e sem "{{" (não pode virar variável de outra view do LegacyView). */
    private static function text(?string $value): string
    {
        return str_replace('{{', '{&#123;', e((string) $value));
    }

    private static function datetime(?CarbonInterface $date): string
    {
        return $date?->translatedFormat(__('common.datetime_format')) ?? '—';
    }

    private function gatewayLabel(NumberPayment $payment): string
    {
        $key = (string) ($payment->gateway ?: NumberPayment::DEFAULT_GATEWAY);

        return $this->gatewayLabels[$key] ??= $this->gateways->labelFor($key, new Customer);
    }

    private function methodLabel(NumberPayment $payment): string
    {
        return in_array($payment->method, PlatformPayments::METHODS, true)
            ? __('platform.payments.methods.'.$payment->method)
            : (string) $payment->method;
    }

    /** Status local + "ocorrência" (aberta) ou "em análise" (Checkout Pro pendente no gateway). */
    private function statusBadges(NumberPayment $payment): string
    {
        $badges = AdminUi::badge(AdminUi::paymentStatus((string) $payment->status));

        if ($payment->isPending() && $payment->isInReview()) {
            $badges .= ' '.AdminUi::badge('pending', __('platform.payments.badge.review'));
        }

        if ($payment->hasOpenIssue()) {
            $badges .= ' '.AdminUi::badge('rejected', __('platform.payments.badge.issue'));
        }

        return $badges;
    }

    /** Explicação da ocorrência (texto do /admin, endereçado ao dono). Texto puro, escapar ao exibir. */
    private function issueText(NumberPayment $payment): string
    {
        return $payment->raffle ? $this->adminPayments->issueText($payment->raffle, $payment) : __('admin.manage.payments.issue.unknown');
    }

    /**
     * @param  array{chip: string, counts: array<string, int>, filters: array<string, string>}  $result
     * @param  array<string, string>  $filters
     * @param  list<string>  $gatewayKeys
     */
    private function toolbar(array $result, array $filters, string $clear, array $gatewayKeys): string
    {
        $keep = array_diff_key($filters, ['status' => true, 'days' => true]);

        $chips = '';
        foreach (PlatformPayments::CHIPS as $key) {
            $active = $result['chip'] === $key;
            $query = array_merge($keep, $key === 'all' ? [] : ['status' => $key]);
            $tone = $key === 'issue' && $result['counts'][$key] > 0 ? ' adm-chip__count--danger' : '';

            $chips .= '<a class="adm-chip'.($active ? ' is-active' : '').'" href="'.e(route('platform.payments.index', $query)).'"'
                .($active ? ' aria-current="true"' : '').'>'
                .e(__('platform.payments.chips.'.$key))
                .'<span class="adm-chip__count'.$tone.'">'.AdminUi::integer($result['counts'][$key]).'</span></a>';
        }

        $methods = '<option value="">'.e(__('platform.payments.toolbar.method_all')).'</option>';
        foreach (PlatformPayments::METHODS as $method) {
            $methods .= '<option value="'.e($method).'"'.($result['filters']['method'] === $method ? ' selected' : '').'>'
                .e(__('platform.payments.methods.'.$method)).'</option>';
        }

        $gateways = '<option value="">'.e(__('platform.payments.toolbar.gateway_all')).'</option>';
        foreach ($gatewayKeys as $gateway) {
            $gateways .= '<option value="'.e($gateway).'"'.($result['filters']['gateway'] === $gateway ? ' selected' : '').'>'
                .e($this->gateways->labelFor($gateway, new Customer)).'</option>';
        }

        $hidden = '';
        foreach (['status', 'days', 'owner', 'raffle'] as $key) {
            if (isset($filters[$key])) {
                $hidden .= '<input type="hidden" name="'.$key.'" value="'.e($filters[$key]).'">';
            }
        }

        return LegacyView::render('platform/modules/payments/toolbar', [
            'action' => e(route('platform.payments.index')),
            'hidden' => $hidden,
            'scope' => $this->scopeChips($filters),
            'q' => e($result['filters']['q']),
            'from' => e($result['filters']['from']),
            'to' => e($result['filters']['to']),
            'methods' => $methods,
            'gateways' => $gateways,
            'chips' => $chips,
            'clear' => $filters !== [] ? $clear : '',
        ]);
    }

    /**
     * Filtro de dono/rifa ativo (vindo do detalhe do dono ou da rifa), com o nome e um link para tirar o filtro.
     *
     * @param  array<string, string>  $filters
     */
    private function scopeChips(array $filters): string
    {
        $html = '';
        $names = [
            'owner' => isset($filters['owner']) ? Customer::query()->whereKey((int) $filters['owner'])->value('name') : null,
            'raffle' => isset($filters['raffle']) ? Raffle::query()->whereKey((int) $filters['raffle'])->value('title') : null,
        ];

        foreach ($names as $key => $name) {
            if (! isset($filters[$key])) {
                continue;
            }

            $html .= '<a class="adm-chip is-active" href="'.e(route('platform.payments.index', array_diff_key($filters, [$key => true]))).'"'
                .' title="'.e(__('platform.payments.toolbar.remove_scope')).'">'
                .e(__('platform.payments.toolbar.scope_'.$key, ['name' => $name ?? '#'.$filters[$key]]))
                .'<i class="bi bi-x" aria-hidden="true"></i></a>';
        }

        return $html === '' ? '' : '<div class="adm-chips">'.$html.'</div>';
    }

    private function row(NumberPayment $payment, bool $queue): string
    {
        $raffle = $payment->raffle;
        $owner = $raffle?->customer;
        $buyer = $payment->customer;
        $link = e(route('platform.payments.show', $payment->id));
        $ownerEmail = PersonalData::maskEmail($owner?->email);
        $buyerEmail = PersonalData::maskEmail($buyer?->email);
        $count = count((array) $payment->numbers);

        $issue = $payment->hasOpenIssue()
            ? '<span class="adm-cell-sub">'.self::text($this->issueText($payment)).'</span>'
            : '';

        $age = $queue && $payment->created_at
            ? '<span class="adm-cell-sub">'.e(__('platform.payments.table.since', ['when' => $payment->created_at->diffForHumans()])).'</span>'
            : '';

        $cells = '<td data-label="'.e(__('platform.payments.table.payment')).'"><a class="adm-rl__link" href="'.$link.'"><strong>#'.$payment->id.'</strong></a>'
            .'<span class="adm-cell-sub adm-num">'.e(self::datetime($payment->created_at)).'</span>'.$age.'</td>'
            .'<td data-label="'.e(__('platform.payments.table.raffle')).'">'
            .($raffle ? '<a href="'.e(route('platform.raffles.show', $raffle->id)).'">'.self::text($raffle->title).'</a>' : e(__('platform.payments.detail.raffle_deleted')))
            .($owner ? '<span class="adm-cell-sub">'.self::text($owner->name).($ownerEmail !== '' ? ' · '.e($ownerEmail) : '').'</span>' : '').'</td>'
            .'<td data-label="'.e(__('platform.payments.table.buyer')).'">'.self::text(trim((string) $buyer?->name) ?: __('admin.manage.unknown_buyer'))
            .($buyerEmail !== '' ? '<span class="adm-cell-sub">'.e($buyerEmail).'</span>' : '').'</td>'
            .'<td data-label="'.e(__('platform.payments.table.method')).'">'.e($this->methodLabel($payment))
            .'<span class="adm-cell-sub">'.e($this->gatewayLabel($payment)).' · '.e(trans_choice('platform.payments.table.numbers', $count, ['count' => AdminUi::integer($count)])).'</span></td>'
            .'<td data-label="'.e(__('platform.payments.table.status')).'">'.$this->statusBadges($payment).$issue.'</td>'
            .'<td class="is-num" data-label="'.e(__('platform.payments.table.amount')).'">'.e(Money::format((float) $payment->amount, NumberPayment::CURRENCY)).'</td>';

        return '<tr>'.$cells.'</tr>';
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

    /** @param  array<string, string>  $items  chave (rótulo em platform.payments.detail.fields.{chave}) => HTML já escapado */
    private function definitionList(array $items): string
    {
        $rows = '';
        foreach ($items as $key => $value) {
            $rows .= '<div class="adm-dl__row"><dt>'.e(__('platform.payments.detail.fields.'.$key)).'</dt><dd>'.$value.'</dd></div>';
        }

        return '<dl class="adm-dl">'.$rows.'</dl>';
    }

    private function summary(NumberPayment $payment): string
    {
        $numbers = array_map('intval', (array) $payment->numbers);
        $labels = $payment->raffle ? array_map(fn (int $number) => $payment->raffle->label($number), $numbers) : array_map('strval', $numbers);

        $items = [
            'status' => $this->statusBadges($payment),
            'gateway_status' => '<span class="adm-num">'.e(trim($payment->gateway_status.' '.($payment->gateway_status_detail ? '('.$payment->gateway_status_detail.')' : '')) ?: '—').'</span>',
            'method' => e($this->methodLabel($payment)),
            'gateway' => e($this->gatewayLabel($payment)),
            'reference' => '<span class="adm-num">'.e((string) ($payment->gateway_payment_id ?: '—')).'</span>',
            'amount' => e(Money::format((float) $payment->amount, NumberPayment::CURRENCY)),
            'numbers' => '<span class="adm-num">'.e($labels === [] ? '—' : implode(', ', $labels)).'</span>',
            'created' => e(self::datetime($payment->created_at)),
            'expires_at' => e(self::datetime($payment->expires_at)),
            'paid_at' => e(self::datetime($payment->paid_at)),
        ];

        foreach (['refunded_at', 'released_at', 'checked_at'] as $column) {
            if ($payment->{$column} !== null) {
                $items[$column] = e(self::datetime($payment->{$column}));
            }
        }

        $duplicates = array_values(array_map('strval', $payment->gateway_duplicate_payment_ids ?? []));
        if ($duplicates !== []) {
            $items['duplicates'] = '<span class="adm-num">'.e(implode(', ', $duplicates)).'</span>';
        }

        return $this->definitionList($items);
    }

    /** Rifa, dono e comprador (dados completos só aqui, no detalhe). */
    private function parties(NumberPayment $payment): string
    {
        $raffle = $payment->raffle;
        $owner = $raffle?->customer;
        $buyer = $payment->customer;

        $items = [
            'raffle' => $raffle
                ? '<a href="'.e(route('platform.raffles.show', $raffle->id)).'">'.self::text($raffle->title).'</a>'
                    .'<span class="adm-cell-sub">#'.$raffle->id.' · '.e($raffle->share_code).'</span>'
                    .($raffle->isSuspended() ? ' '.AdminUi::badge('suspended') : '')
                : e(__('platform.payments.detail.raffle_deleted')),
            'owner' => $owner
                ? '<a href="'.e(route('platform.customers.show', $owner->id)).'">'.self::text($owner->name).'</a>'
                    .'<span class="adm-cell-sub">'.e((string) $owner->email).'</span>'
                : '—',
            'buyer' => $buyer
                ? self::text(trim((string) $buyer->name) ?: __('admin.manage.unknown_buyer'))
                    .'<span class="adm-cell-sub">'.e((string) $buyer->email).($buyer->phone ? ' · '.e((string) $buyer->phone) : '').'</span>'
                : e(__('admin.manage.unknown_buyer')),
        ];

        return $this->definitionList($items);
    }

    private function issueSection(NumberPayment $payment): string
    {
        $open = $payment->hasOpenIssue();
        $state = $open
            ? AdminUi::badge('rejected', __('platform.payments.badge.issue'))
            : AdminUi::badge('paid', __('platform.payments.detail.issue_resolved', ['date' => self::datetime($payment->issue_resolved_at)]));

        $body = '<p>'.$state.'</p>'
            .LegacyView::render('admin/components/notice', [
                'tone' => $open ? 'danger' : 'paid',
                'role' => $open ? 'alert' : 'status',
                'icon' => $open ? 'bi-exclamation-triangle-fill' : 'bi-check-circle-fill',
                'message' => self::text($this->issueText($payment)),
            ])
            .'<p class="adm-hint">'.e(__('platform.payments.detail.issue_guidance')).'</p>';

        return $this->card('adm-payment-issue', 'bi-exclamation-octagon', __('platform.payments.detail.issue'), $body);
    }

    private function auditSection(NumberPayment $payment): string
    {
        $logs = PlatformAuditLog::query()
            ->with('admin:id,name')
            ->where('subject_type', $payment->getMorphClass())
            ->where('subject_id', $payment->id)
            ->latest('id')
            ->limit(20)
            ->get();

        $items = '';
        foreach ($logs as $log) {
            $label = PlatformAudit::label($log->action);
            $reason = data_get($log->changes, 'after.reason');
            $before = data_get($log->changes, 'before.status');
            $after = data_get($log->changes, 'after.status');
            $note = match (true) {
                is_string($reason) && $reason !== '' => '<span class="adm-cell-sub">'.self::text(__('platform.customers.detail.audit.reason', ['reason' => $reason])).'</span>',
                is_string($after) => '<span class="adm-cell-sub adm-num">'.e($before.' → '.$after).'</span>',
                default => '',
            };

            $items .= '<li class="adm-timeline__item">'
                .'<span class="adm-timeline__icon" aria-hidden="true"><i class="bi bi-clock-history"></i></span>'
                .'<div class="adm-timeline__body">'
                .'<p class="adm-timeline__text"><strong>'.e($label).'</strong> · '.self::text($log->admin?->name ?? __('platform.customers.detail.audit.system')).'</p>'
                .$note
                .'<time class="adm-timeline__date adm-num" datetime="'.e($log->created_at?->toIso8601String() ?? '').'">'.e(self::datetime($log->created_at)).'</time>'
                .'</div></li>';
        }

        return $this->card('adm-payment-audit', 'bi-clock-history', __('platform.raffles.detail.audit.title'), $items === ''
            ? '<p class="adm-muted-note">'.e(__('platform.raffles.detail.audit.empty')).'</p>'
            : '<ol class="adm-timeline">'.$items.'</ol>');
    }

    /** Sincronizar (pendente/substituído na conta conectada) e resolver (ocorrência aberta), só com payments.manage. */
    private function manageSection(NumberPayment $payment, PlatformPaymentActions $actions): string
    {
        if (Gate::denies('platform.payments.manage')) {
            return '';
        }

        $forms = '';
        $blocked = $actions->checkability($payment);
        if ($blocked === null) {
            $forms .= LegacyView::render('platform/modules/payments/actions/sync', ['action' => e(route('platform.payments.sync', $payment->id))]);
        } elseif ($blocked === PlatformPaymentActions::SYNC_OTHER_ACCOUNT) {
            $forms .= '<p class="adm-hint">'.e(__('platform.payments.flash.sync_other_account')).'</p>';
        }

        if ($payment->hasOpenIssue()) {
            $forms .= LegacyView::render('platform/modules/payments/actions/resolve', ['action' => e(route('platform.payments.resolve', $payment->id))]);
        }

        $forms .= '<p class="adm-hint">'.e(__('platform.payments.detail.no_refund')).'</p>';

        return $this->card('adm-payment-actions', 'bi-shield-lock', __('platform.raffles.detail.manage.title'), '<div class="adm-actions-list">'.$forms.'</div>');
    }
}
