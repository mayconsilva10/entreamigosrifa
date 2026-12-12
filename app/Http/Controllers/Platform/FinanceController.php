<?php

namespace App\Http\Controllers\Platform;

use App\Models\PlatformAuditLog;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\AdminPaymentHistory;
use App\Services\Platform\PlatformFinance;
use App\Services\Platform\PlatformFinanceActions;
use App\Services\Platform\PlatformRaffleActions;
use App\Services\PlatformAudit;
use App\Services\ReleaseFee;
use App\Support\AdminUi;
use App\Support\LegacyView;
use App\Support\Money;
use App\Support\PersonalData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Financeiro da gestão: tarifas de liberação (receita da plataforma). Lista com período/situação/gateway/busca e totais,
 * detalhe com o payload resumido (nunca o JSON cru), conferência e estorno no gateway em que a tarifa foi cobrada
 * (conta salva na gestão, não o gateway ativo), estorno manual das liberações manuais e CSV do filtro.
 */
class FinanceController extends PlatformController
{
    private const REASON_MAX = 500;

    /** Badge de cada grupo de situação. */
    private const BADGES = ['approved' => 'paid', 'pending' => 'pending', 'refunded' => 'refunded', 'failed' => 'rejected'];

    /** Métodos com rótulo traduzido (platform.finance.methods.*); os demais aparecem como vieram. */
    private const METHODS = ['pix', 'credit_card', 'debit_card', 'account_money', 'ticket', 'bank_transfer'];

    public function index(Request $request, PlatformFinance $finance): string
    {
        $result = $finance->search($request->query());
        $filters = array_filter($result['filters'], fn ($value) => $value !== '');

        $rows = '';
        foreach ($result['items'] as $transaction) {
            $rows .= $this->row($transaction);
        }

        $clear = '<a class="adm-btn adm-btn--secondary" href="'.e(route('platform.finance.index')).'"><i class="bi bi-x-circle" aria-hidden="true"></i>'
            .e(__('platform.finance.toolbar.clear')).'</a>';

        $body = match (true) {
            $rows !== '' => LegacyView::render('platform/modules/finance/table', ['rows' => $rows]),
            $result['counts']['all'] === 0 && $filters === [] => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-cash-coin',
                'title' => e(__('platform.finance.empty.none_title')),
                'text' => e(__('platform.finance.empty.none_text')),
                'cta' => '',
            ]),
            default => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-search',
                'title' => e(__('platform.finance.empty.filter_title')),
                'text' => e(__('platform.finance.empty.filter_text')),
                'cta' => $clear,
            ]),
        };

        $content = LegacyView::render('platform/modules/finance/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('platform.nav.finance')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('platform.finance.subtitle')).'</p>',
                'actions' => '<a class="adm-btn adm-btn--secondary" href="'.e(route('platform.finance.export', $filters)).'" data-finance-export>'
                    .'<i class="bi bi-download" aria-hidden="true"></i>'.e(__('platform.finance.export')).'</a>',
            ]),
            'kpis' => $this->totalsKpis($result['totals']),
            'toolbar' => $this->toolbar($result, $filters, $clear),
            'body' => $body,
            'pagination' => $this->pagination(route('platform.finance.index'), $filters, $result['total'], $result['page'], $result['per_page']),
        ]);

        return $this->panel(__('platform.nav.finance'), $content, 'finance');
    }

    public function show(int $transaction): string
    {
        $model = $this->transaction($transaction);
        $raffle = $model->raffle;
        $group = PlatformFinance::group($model->status);

        $breadcrumb = '<nav class="adm-breadcrumb" aria-label="'.e(__('platform.raffles.detail.breadcrumb')).'">'
            .'<a href="'.e(route('platform.finance.index')).'">'.e(__('platform.nav.finance')).'</a>'
            .'<i class="bi bi-chevron-right" aria-hidden="true"></i><span aria-current="page">#'.$model->id.'</span></nav>';

        $content = LegacyView::render('platform/modules/finance/show', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => $breadcrumb,
                'title' => e(__('platform.finance.detail.title', ['id' => $model->id])),
                'subtitle' => '<p class="adm-page-header__subtitle">'.$this->badge($model).' '
                    .e(Money::format(AdminPaymentHistory::amount($model), PlatformSetting::FEE_CURRENCY)).'</p>',
                'actions' => '',
            ]),
            'notice' => $group === 'approved' && $raffle?->isSuspended() && $raffle->status === Raffle::STATUS_AWAITING_PAYMENT
                ? LegacyView::render('admin/components/notice', [
                    'tone' => 'pending',
                    'role' => 'status',
                    'icon' => 'bi-pause-circle-fill',
                    'message' => e(__('platform.finance.detail.kept_suspended')),
                ])
                : '',
            'summary' => $this->card('adm-finance-summary', 'bi-receipt', __('platform.finance.detail.summary'), $this->summary($model)),
            'raffle' => $this->card('adm-finance-raffle', 'bi-ticket-detailed', __('platform.finance.detail.raffle'), $this->raffleSummary($model)),
            'audit' => Gate::allows('platform.audit.view') ? $this->auditSection($model) : '',
            'manage' => $this->manageSection($model),
        ]);

        return $this->panel(__('platform.finance.detail.title', ['id' => $model->id]), $content, 'finance');
    }

    public function check(int $transaction, PlatformFinanceActions $actions): RedirectResponse
    {
        $model = $this->transaction($transaction);

        if ($actions->gatewayFor($model) === null) {
            return $this->back($model, 'danger', __('platform.finance.flash.not_checkable'));
        }

        $result = $actions->check($model);
        $gateway = PlatformFinance::gatewayLabel($model);

        if ($result === PlatformFinanceActions::NOT_CONNECTED) {
            return $this->back($model, 'danger', __('platform.finance.flash.not_connected', ['gateway' => $gateway]));
        }

        $failed = [PlatformFinanceActions::CHECK_UNAVAILABLE, PlatformFinanceActions::CHECK_NOT_FOUND, PlatformFinanceActions::CHECK_MISMATCH, PlatformFinanceActions::CHECK_APPROVED_NOT_COVERING];
        $type = in_array($result, $failed, true) ? 'danger' : 'success';

        return $this->back($model, $type, __('platform.finance.flash.check_'.$result, ['status' => (string) $model->fresh()?->status, 'gateway' => $gateway]));
    }

    public function refund(Request $request, int $transaction, PlatformFinanceActions $actions): RedirectResponse
    {
        $model = $this->transaction($transaction);
        $reason = mb_substr(trim((string) $request->input('reason')), 0, self::REASON_MAX);

        if (PlatformFinance::group($model->status) !== 'approved') {
            return $this->back($model, 'danger', __('platform.finance.flash.not_refundable'));
        }

        if (mb_strlen($reason) < 3) {
            return $this->back($model, 'danger', __('platform.raffles.flash.reason_required'));
        }

        $result = $actions->refund($model, $reason);
        $gateway = PlatformFinance::gatewayLabel($model);

        return match ($result) {
            PlatformFinanceActions::REFUND_MARKED => $this->back($model, 'success', __('platform.finance.flash.refunded')),
            PlatformFinanceActions::REFUND_DONE, PlatformFinanceActions::REFUND_ALREADY => $this->back($model, 'success', __('platform.finance.flash.refund_'.$result, ['gateway' => $gateway])),
            PlatformFinanceActions::NOT_CONNECTED => $this->back($model, 'danger', __('platform.finance.flash.not_connected', ['gateway' => $gateway])),
            default => $this->back($model, 'danger', __('platform.finance.flash.refund_'.$result, ['gateway' => $gateway])),
        };
    }

    /** CSV do filtro atual (stream em lotes, cabeçalho traduzido, valores com ponto decimal). */
    public function export(Request $request, PlatformFinance $finance): StreamedResponse
    {
        $filters = $finance->filters($request->query());
        PlatformAudit::record('finance.exported', null, ['filters' => array_filter($filters, fn ($value) => $value !== '')]);

        $columns = ['id', 'created_at', 'status', 'group', 'gateway', 'reference', 'raffle_id', 'raffle', 'owner_id', 'owner', 'amount', 'currency'];
        $filename = __('platform.finance.csv.filename').'-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($finance, $filters, $columns) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map(fn (string $column) => __('platform.finance.csv.'.$column), $columns));

            foreach ($finance->export($filters) as $transaction) {
                $raffle = $transaction->raffle;
                fputcsv($out, array_map([self::class, 'csvCell'], [
                    $transaction->id,
                    $transaction->created_at?->format('Y-m-d H:i:s') ?? '',
                    (string) $transaction->status,
                    __('platform.finance.status.'.PlatformFinance::group($transaction->status)),
                    (string) $transaction->gateway,
                    (string) $transaction->gateway_reference,
                    $transaction->raffle_id ?? '',
                    (string) $raffle?->title,
                    $raffle?->customer_id ?? '',
                    (string) $raffle?->customer?->name,
                    number_format(AdminPaymentHistory::amount($transaction), 2, '.', ''),
                    PlatformSetting::FEE_CURRENCY,
                ]));
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Célula sem fórmula (CSV injection: texto do usuário começando com = + - @ vira texto). */
    private static function csvCell(int|string $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value) ? "'".$value : $value;
    }

    private function transaction(int $id): Transaction
    {
        return Transaction::query()->with(['raffle.customer:id,name,email'])->findOrFail($id);
    }

    private function back(Transaction $transaction, string $type, string $message): RedirectResponse
    {
        return redirect()->route('platform.finance.show', $transaction->id)->with('toast', [$type, $message]);
    }

    /** Texto do usuário escapado e sem "{{" (não pode virar variável de outra view do LegacyView). */
    private static function text(?string $value): string
    {
        return str_replace('{{', '{&#123;', e((string) $value));
    }

    /** @return array<string, mixed> */
    private static function payload(Transaction $transaction): array
    {
        return json_decode((string) $transaction->payload, true) ?: [];
    }

    private function badge(Transaction $transaction): string
    {
        $group = PlatformFinance::group($transaction->status);

        return AdminUi::badge(self::BADGES[$group], __('platform.finance.status.'.$group));
    }

    /** @param  array<string, array{amount: float, count: int}>  $totals */
    private function totalsKpis(array $totals): string
    {
        $icons = ['approved' => 'bi-check-circle', 'pending' => 'bi-hourglass-split', 'refunded' => 'bi-arrow-counterclockwise'];

        $kpis = '';
        foreach (PlatformFinance::TOTALS as $group) {
            $kpis .= AdminUi::kpi([
                'label' => e(__('platform.finance.kpi.'.$group)),
                'value' => e(Money::format($totals[$group]['amount'], PlatformSetting::FEE_CURRENCY)),
                'raw' => $totals[$group]['amount'],
                'format' => 'money',
                'currency' => PlatformSetting::FEE_CURRENCY,
                'icon' => $icons[$group],
                'hint' => e(trans_choice('platform.finance.kpi.count', $totals[$group]['count'], ['count' => AdminUi::integer($totals[$group]['count'])])),
            ]);
        }

        return '<section class="adm-kpis" aria-label="'.e(__('platform.finance.kpi.region')).'" data-finance-totals>'.$kpis.'</section>';
    }

    /**
     * @param  array{chip: string, counts: array<string, int>, filters: array{q: string, status: string, gateway: string, from: string, to: string}}  $result
     * @param  array<string, string>  $filters
     */
    private function toolbar(array $result, array $filters, string $clear): string
    {
        $keep = array_diff_key($filters, ['status' => true]);

        $chips = '';
        foreach (PlatformFinance::CHIPS as $key) {
            $active = $result['chip'] === $key;
            $query = array_merge($keep, $key === 'all' ? [] : ['status' => $key]);
            $tone = in_array($key, ['refunded', 'failed'], true) && $result['counts'][$key] > 0 ? ' adm-chip__count--danger' : '';

            $chips .= '<a class="adm-chip'.($active ? ' is-active' : '').'" href="'.e(route('platform.finance.index', $query)).'"'
                .($active ? ' aria-current="true"' : '').'>'
                .e(__('platform.finance.chips.'.$key))
                .'<span class="adm-chip__count'.$tone.'">'.AdminUi::integer($result['counts'][$key]).'</span></a>';
        }

        $finance = app(PlatformFinance::class);
        $gateways = '<option value="">'.e(__('platform.finance.toolbar.gateway_all')).'</option>';
        foreach ($finance->gatewayFilters() as $gateway) {
            $gateways .= '<option value="'.e($gateway).'"'.($result['filters']['gateway'] === $gateway ? ' selected' : '').'>'
                .e($finance->filterLabel($gateway)).'</option>';
        }

        return LegacyView::render('platform/modules/finance/toolbar', [
            'action' => e(route('platform.finance.index')),
            'status' => isset($filters['status']) ? '<input type="hidden" name="status" value="'.e($filters['status']).'">' : '',
            'q' => e($result['filters']['q']),
            'from' => e($result['filters']['from']),
            'to' => e($result['filters']['to']),
            'gateways' => $gateways,
            'chips' => $chips,
            'clear' => $filters !== [] ? $clear : '',
        ]);
    }

    private function row(Transaction $transaction): string
    {
        $raffle = $transaction->raffle;
        $owner = $raffle?->customer;
        $link = e(route('platform.finance.show', $transaction->id));
        $email = PersonalData::maskEmail($owner?->email);

        $cells = '<td data-label="'.e(__('platform.finance.table.transaction')).'"><a class="adm-rl__link" href="'.$link.'"><strong>#'.$transaction->id.'</strong></a>'
            .'<span class="adm-cell-sub adm-num">'.e($transaction->created_at?->translatedFormat(__('common.datetime_format')) ?? '').'</span></td>'
            .'<td data-label="'.e(__('platform.finance.table.raffle')).'">'
            .($raffle ? '<a href="'.e(route('platform.raffles.show', $raffle->id)).'">'.self::text($raffle->title).'</a>' : e(__('platform.finance.detail.raffle_deleted')))
            .($owner ? '<span class="adm-cell-sub">'.self::text($owner->name).($email !== '' ? ' · '.e($email) : '').'</span>' : '').'</td>'
            .'<td data-label="'.e(__('platform.finance.table.gateway')).'">'.e(PlatformFinance::gatewayLabel($transaction))
            .'<span class="adm-cell-sub adm-num">'.e((string) $transaction->gateway_reference).'</span></td>'
            .'<td data-label="'.e(__('platform.finance.table.status')).'">'.$this->badge($transaction).'</td>'
            .'<td class="is-num" data-label="'.e(__('platform.finance.table.amount')).'">'.e(Money::format(AdminPaymentHistory::amount($transaction), PlatformSetting::FEE_CURRENCY)).'</td>';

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

    /** @param  array<string, string>  $items  chave (rótulo em platform.finance.detail.fields.{chave}) => HTML já escapado */
    private function definitionList(array $items): string
    {
        $rows = '';
        foreach ($items as $key => $value) {
            $rows .= '<div class="adm-dl__row"><dt>'.e(__('platform.finance.detail.fields.'.$key)).'</dt><dd>'.$value.'</dd></div>';
        }

        return '<dl class="adm-dl">'.$rows.'</dl>';
    }

    /** Payload resumido: situação, método, data, valor (e, na liberação manual, tipo e motivo). */
    private function summary(Transaction $transaction): string
    {
        $payload = self::payload($transaction);
        $datetime = __('common.datetime_format');
        $manual = $transaction->gateway === PlatformRaffleActions::GATEWAY_MANUAL;

        $method = (string) (data_get($payload, 'payment_method_id') ?? data_get($payload, 'payment_type_id') ?? data_get($payload, 'payment_type') ?? '');
        $methodLabel = match (true) {
            $manual => PlatformRaffleActions::kindLabel((string) data_get($payload, 'kind')),
            in_array($method, self::METHODS, true) => __('platform.finance.methods.'.$method),
            default => $method !== '' ? $method : '—',
        };

        $items = [
            'status' => $this->badge($transaction).' <span class="adm-cell-sub adm-num">'.e((string) ($transaction->status ?: '—')).'</span>',
            'gateway' => e(PlatformFinance::gatewayLabel($transaction)),
            'reference' => '<span class="adm-num">'.e((string) ($transaction->gateway_reference ?: '—')).'</span>',
            'method' => e($methodLabel),
            'amount' => e(Money::format(AdminPaymentHistory::amount($transaction), PlatformSetting::FEE_CURRENCY)),
        ];

        if (is_numeric(data_get($payload, 'net_received_amount'))) {
            $items['net'] = e(Money::format((float) data_get($payload, 'net_received_amount'), PlatformSetting::FEE_CURRENCY));
        }

        $items['paid_at'] = e(self::date(data_get($payload, 'date_approved'))?->translatedFormat($datetime) ?? '—');
        $items['created'] = e($transaction->created_at?->translatedFormat($datetime) ?? '—');

        if ($checked = self::date(data_get($payload, 'checked_at'))) {
            $items['checked_at'] = e($checked->translatedFormat($datetime));
        }

        if ($manual && is_string(data_get($payload, 'reason'))) {
            $items['reason'] = self::text(data_get($payload, 'reason'));
        }

        $refundReason = data_get($payload, 'refund.reason') ?? data_get($payload, 'refunded_manually.reason');
        if (is_string($refundReason)) {
            $items['refund_reason'] = self::text($refundReason);
        }

        return $this->definitionList($items);
    }

    private function raffleSummary(Transaction $transaction): string
    {
        $raffle = $transaction->raffle;
        if (! $raffle) {
            return '<p class="adm-muted-note">'.e(__('platform.finance.detail.raffle_deleted')).'</p>';
        }

        $owner = $raffle->customer;
        $status = AdminUi::badge(AdminUi::raffleStatus((int) $raffle->status, $raffle->winnersList() !== []));

        return $this->definitionList([
            'raffle' => '<a href="'.e(route('platform.raffles.show', $raffle->id)).'">'.self::text($raffle->title).'</a>'
                .'<span class="adm-cell-sub">#'.$raffle->id.' · '.e($raffle->share_code).'</span>',
            'raffle_status' => $raffle->isSuspended() ? $status.' '.AdminUi::badge('suspended') : $status,
            'owner' => $owner ? '<a href="'.e(route('platform.customers.show', $owner->id)).'">'.self::text($owner->name).'</a>'
                .'<span class="adm-cell-sub">'.e((string) $owner->email).'</span>' : '—',
            'current_fee' => e(Money::format(ReleaseFee::amount($raffle), PlatformSetting::FEE_CURRENCY)),
        ]);
    }

    private function auditSection(Transaction $transaction): string
    {
        $logs = PlatformAuditLog::query()
            ->with('admin:id,name')
            ->where('subject_type', $transaction->getMorphClass())
            ->where('subject_id', $transaction->id)
            ->latest('id')
            ->limit(20)
            ->get();

        $items = '';
        foreach ($logs as $log) {
            $label = PlatformAudit::label($log->action);
            $reason = data_get($log->changes, 'after.reason');
            $status = data_get($log->changes, 'after.status');
            $note = is_string($reason) && $reason !== ''
                ? '<span class="adm-cell-sub">'.self::text(__('platform.customers.detail.audit.reason', ['reason' => $reason])).'</span>'
                : (is_string($status) ? '<span class="adm-cell-sub adm-num">'.e(data_get($log->changes, 'before.status').' → '.$status).'</span>' : '');

            $items .= '<li class="adm-timeline__item">'
                .'<span class="adm-timeline__icon" aria-hidden="true"><i class="bi bi-clock-history"></i></span>'
                .'<div class="adm-timeline__body">'
                .'<p class="adm-timeline__text"><strong>'.e($label).'</strong> · '.self::text($log->admin?->name ?? __('platform.customers.detail.audit.system')).'</p>'
                .$note
                .'<time class="adm-timeline__date adm-num" datetime="'.e($log->created_at?->toIso8601String() ?? '').'">'.e($log->created_at?->translatedFormat(__('common.datetime_format')) ?? '').'</time>'
                .'</div></li>';
        }

        return $this->card('adm-finance-audit', 'bi-clock-history', __('platform.raffles.detail.audit.title'), $items === ''
            ? '<p class="adm-muted-note">'.e(__('platform.raffles.detail.audit.empty')).'</p>'
            : '<ol class="adm-timeline">'.$items.'</ol>');
    }

    /**
     * Conferir no gateway da tarifa (cobrada num gateway do registro, com id) e estornar (aprovada: no gateway ou, na
     * liberação manual, só marcar), só com finance.manage.
     */
    private function manageSection(Transaction $transaction): string
    {
        if (Gate::denies('platform.finance.manage')) {
            return '';
        }

        $inGateway = app(PlatformFinanceActions::class)->gatewayFor($transaction) !== null;
        $label = ['gateway' => PlatformFinance::gatewayLabel($transaction)];

        $forms = '';
        if ($inGateway) {
            $forms .= LegacyView::render('platform/modules/finance/actions/check', [
                'action' => e(route('platform.finance.check', $transaction->id)),
                'hint' => e(__('platform.finance.check.hint', $label)),
                'submit' => e(__('platform.finance.check.submit', $label)),
            ]);
        }

        if (PlatformFinance::group($transaction->status) === 'approved') {
            $texts = $transaction->gatewayKey() !== null ? 'platform.finance.refund.gateway.' : 'platform.finance.refund.';
            $forms .= LegacyView::render('platform/modules/finance/actions/refund', [
                'action' => e(route('platform.finance.refund', $transaction->id)),
                'title' => e(__($texts.'title', $label)),
                'hint' => e(__($texts.'hint', $label)),
                'submit' => e(__($texts.'submit', $label)),
                'confirm_title' => e(__($texts.'confirm_title', $label)),
                'confirm_text' => e(__($texts.'confirm_text', $label)),
            ]);
        }

        return $forms === '' ? '' : $this->card('adm-finance-actions', 'bi-shield-lock', __('platform.raffles.detail.manage.title'), '<div class="adm-actions-list">'.$forms.'</div>');
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }
}
