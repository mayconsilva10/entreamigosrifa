<?php

namespace App\Http\Controllers\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Platform\CustomerImpersonation;
use App\Services\Platform\PlatformCustomerDetail;
use App\Services\Platform\PlatformCustomerList;
use App\Services\PlatformAudit;
use App\Support\AdminUi;
use App\Support\LegacyView;
use App\Support\Money;
use App\Support\PersonalData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Donos de rifa na gestão: lista (busca, chips com contagem, ordenação), detalhe e ações auditadas
 * (bloquear/desbloquear, link de redefinição de senha, desconectar Mercado Pago, editar dados, entrar como dono).
 * Listas mostram contato mascarado; o dado completo só no detalhe. Tokens do Mercado Pago nunca aparecem.
 */
class CustomerController extends PlatformController
{
    private const REASON_MAX = 500;

    public function index(Request $request, PlatformCustomerList $list): string
    {
        $canPayments = Gate::allows('platform.payments.view');
        $result = $list->search($request->query(), $canPayments);
        $filters = array_filter([
            'status' => $result['status'],
            'mp' => $result['mp'],
            'q' => $result['q'],
            'sort' => $result['sort'] === 'recent' ? '' : $result['sort'],
        ], fn ($value) => $value !== '');

        $rows = '';
        foreach ($result['items'] as $customer) {
            $rows .= $this->row($customer, $canPayments);
        }

        $clear = '<a class="adm-btn adm-btn--secondary" href="'.e(route('platform.customers.index')).'"><i class="bi bi-x-circle" aria-hidden="true"></i>'
            .e(__('platform.customers.toolbar.clear')).'</a>';

        $body = match (true) {
            $rows !== '' => LegacyView::render('platform/modules/customers/table', [
                'volume_head' => $canPayments ? '<th scope="col" class="is-num">'.e(__('platform.customers.table.volume')).'</th>' : '',
                'rows' => $rows,
            ]),
            $result['counts']['all'] === 0 && $result['q'] === '' => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-people',
                'title' => e(__('platform.customers.empty.none_title')),
                'text' => e(__('platform.customers.empty.none_text')),
                'cta' => '',
            ]),
            default => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-search',
                'title' => e(__('platform.customers.empty.filter_title')),
                'text' => e($result['q'] !== '' ? __('platform.customers.empty.filter_query', ['q' => $result['q']]) : __('platform.customers.empty.filter_text')),
                'cta' => $clear,
            ]),
        };

        $content = LegacyView::render('platform/modules/customers/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('platform.nav.customers')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('platform.customers.subtitle')).'</p>',
                'actions' => '',
            ]),
            'toolbar' => $this->toolbar($result, $filters, $canPayments, $clear),
            'body' => $body,
            'pagination' => $this->pagination(route('platform.customers.index'), $filters, $result['total'], $result['page'], $result['per_page']),
        ]);

        return $this->panel(__('platform.nav.customers'), $content, 'customers');
    }

    public function show(int $customer, PlatformCustomerDetail $detail): string
    {
        $owner = $this->owner($customer);
        $canPayments = Gate::allows('platform.payments.view');
        $canFinance = Gate::allows('platform.finance.view');
        $canManage = Gate::allows('platform.customers.manage');
        $data = $detail->load($owner, $canPayments, $canFinance, Gate::allows('platform.audit.view'));

        $breadcrumb = '<nav class="adm-breadcrumb" aria-label="'.e(__('platform.customers.detail.breadcrumb')).'">'
            .'<a href="'.e(route('platform.customers.index')).'">'.e(__('platform.nav.customers')).'</a>'
            .'<i class="bi bi-chevron-right" aria-hidden="true"></i><span aria-current="page">'.e($owner->name).'</span></nav>';

        $actions = Gate::allows(CustomerImpersonation::ABILITY)
            ? LegacyView::render('platform/modules/customers/actions/impersonate', [
                'action' => e(route('platform.customers.impersonate', $owner->id)),
                'name' => e($owner->name),
            ])
            : '';

        $content = LegacyView::render('platform/modules/customers/show', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => $breadcrumb,
                'title' => e($owner->name),
                'subtitle' => '<p class="adm-page-header__subtitle">'.$this->statusBadges($owner).' '
                    .e(__('platform.customers.detail.since', ['date' => $owner->created_at?->translatedFormat(__('common.date_format')) ?? ''])).'</p>',
                'actions' => $actions,
            ]),
            'kpis' => $this->detailKpis($data),
            'profile' => $this->profileCard($owner),
            'mercado_pago' => $this->mercadoPagoCard($owner),
            'raffles' => $this->rafflesSection($data['raffles']),
            'payments' => $data['payments'] === null ? '' : $this->paymentsSection($data['payments']),
            'fees' => $data['fees'] === null ? '' : $this->feesSection($data['fees']),
            'audit' => $data['audit'] === null ? '' : $this->auditSection($data['audit']),
            'manage' => $canManage ? $this->manageSection($owner) : '',
        ]);

        return $this->panel($owner->name, $content, 'customers');
    }

    public function block(Request $request, int $customer): RedirectResponse
    {
        $owner = $this->owner($customer);
        $reason = $this->reason($request, true);

        if ($reason === null) {
            return $this->back($owner, 'danger', __('platform.customers.flash.reason_required'));
        }

        if ($owner->isBlocked()) {
            return $this->back($owner, 'danger', __('platform.customers.flash.already_blocked'));
        }

        $owner->block($reason);
        PlatformAudit::record('customer.blocked', $owner, [
            'before' => ['blocked' => false],
            'after' => ['blocked' => true, 'reason' => $reason],
        ]);

        return $this->back($owner, 'success', __('platform.customers.flash.blocked'));
    }

    public function unblock(Request $request, int $customer): RedirectResponse
    {
        $owner = $this->owner($customer);

        if (! $owner->isBlocked()) {
            return $this->back($owner, 'danger', __('platform.customers.flash.not_blocked'));
        }

        $before = ['blocked' => true, 'blocked_at' => $owner->blocked_at?->toIso8601String(), 'reason' => $owner->blocked_reason];
        $owner->unblock();
        PlatformAudit::record('customer.unblocked', $owner, [
            'before' => $before,
            'after' => array_filter(['blocked' => false, 'reason' => $this->reason($request, false)], fn ($value) => $value !== null && $value !== ''),
        ]);

        return $this->back($owner, 'success', __('platform.customers.flash.unblocked'));
    }

    public function sendPasswordReset(int $customer): RedirectResponse
    {
        $owner = $this->owner($customer);

        if (blank($owner->email)) {
            return $this->back($owner, 'danger', __('platform.customers.flash.no_email'));
        }

        $status = Password::broker('customers')->sendResetLink(['email' => $owner->email]);

        if ($status !== Password::RESET_LINK_SENT) {
            return $this->back($owner, 'danger', __($status === Password::RESET_THROTTLED
                ? 'platform.customers.flash.reset_throttled'
                : 'platform.customers.flash.reset_failed'));
        }

        PlatformAudit::record('customer.password_reset_sent', $owner, ['email' => PersonalData::maskEmail($owner->email)]);

        return $this->back($owner, 'success', __('platform.customers.flash.reset_sent', ['email' => PersonalData::maskEmail($owner->email)]));
    }

    public function disconnectMercadoPago(Request $request, int $customer): RedirectResponse
    {
        $owner = $this->owner($customer);
        $reason = $this->reason($request, true);

        if ($reason === null) {
            return $this->back($owner, 'danger', __('platform.customers.flash.reason_required'));
        }

        if (! $owner->hasMercadoPagoConnected() && ! $owner->hasMercadoPagoTokenError()) {
            return $this->back($owner, 'danger', __('platform.customers.flash.mp_not_connected'));
        }

        $before = [
            'mp_connected' => $owner->hasMercadoPagoConnected(),
            'mp_user_id' => $owner->mercadoPagoAccountId(),
            'mp_token_error_at' => $owner->mercadoPagoTokenErrorAt()?->toIso8601String(),
        ];
        $owner->disconnectMercadoPago();
        PlatformAudit::record('customer.mp_disconnected', $owner, [
            'before' => $before,
            'after' => ['mp_connected' => false],
            'reason' => $reason,
        ]);

        return $this->back($owner, 'success', __('platform.customers.flash.mp_disconnected'));
    }

    public function update(Request $request, int $customer): RedirectResponse
    {
        $owner = $this->owner($customer);
        $input = [
            'name' => trim((string) $request->input('name')),
            'email' => mb_strtolower(trim((string) $request->input('email'))) ?: null,
            'phone' => Customer::onlyDigitsPhone($request->input('phone')) ?: null,
        ];

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('customers', 'email')->ignore($owner->id)],
            'phone' => ['nullable', 'regex:/^\d{10,13}$/'],
        ]);

        if ($validator->fails()) {
            return $this->back($owner, 'danger', (string) $validator->errors()->first());
        }

        $before = [];
        $after = [];
        foreach ($input as $field => $value) {
            if ((string) $owner->getAttribute($field) !== (string) $value) {
                $before[$field] = $owner->getAttribute($field);
                $after[$field] = $value;
            }
        }

        if ($after === []) {
            return $this->back($owner, 'success', __('platform.customers.flash.unchanged'));
        }

        $owner->forceFill($after)->save();
        PlatformAudit::record('customer.updated', $owner, ['before' => $before, 'after' => $after]);

        return $this->back($owner, 'success', __('platform.customers.flash.updated'));
    }

    public function impersonate(Request $request, int $customer, CustomerImpersonation $impersonation): RedirectResponse
    {
        $owner = $this->owner($customer);
        $impersonation->start($this->admin(), $owner, (string) $this->reason($request, false));

        // Vindo do detalhe da rifa: abre a gestão daquela rifa no /admin (só se for do dono)
        $raffleId = (int) $request->input('raffle');
        if ($raffleId > 0 && $owner->raffles()->whereKey($raffleId)->exists()) {
            return redirect('/admin/sortition/'.$raffleId.'/listSortition');
        }

        return redirect('/admin');
    }

    /** Dono de rifa (cliente com pelo menos uma rifa) ou 404. */
    private function owner(int $id): Customer
    {
        return Customer::query()->owners()->findOrFail($id);
    }

    /** Motivo informado no formulário; null quando obrigatório e vazio. */
    private function reason(Request $request, bool $required): ?string
    {
        $reason = mb_substr(trim((string) $request->input('reason')), 0, self::REASON_MAX);

        return $required && mb_strlen($reason) < 3 ? null : $reason;
    }

    private function back(Customer $owner, string $type, string $message): RedirectResponse
    {
        return redirect()->route('platform.customers.show', $owner->id)->with('toast', [$type, $message]);
    }

    /**
     * @param  array{status: string, mp: string, q: string, sort: string, chip: string, counts: array<string, int>}  $result
     * @param  array<string, string>  $filters
     */
    private function toolbar(array $result, array $filters, bool $canPayments, string $clear): string
    {
        $chipQuery = [
            'all' => [],
            'active' => ['status' => 'active'],
            'connected' => ['mp' => 'connected'],
            'error' => ['mp' => 'error'],
            'none' => ['mp' => 'none'],
            'blocked' => ['status' => 'blocked'],
        ];
        $keep = array_intersect_key($filters, array_flip(['q', 'sort']));

        $chips = '';
        foreach (PlatformCustomerList::CHIPS as $key) {
            $active = $result['chip'] === $key;
            $query = array_merge($keep, $chipQuery[$key]);
            $tone = in_array($key, ['error', 'blocked'], true) && $result['counts'][$key] > 0 ? ' adm-chip__count--danger' : '';

            $chips .= '<a class="adm-chip'.($active ? ' is-active' : '').'" href="'.e(route('platform.customers.index', $query)).'"'
                .($active ? ' aria-current="true"' : '').'>'
                .e(__('platform.customers.chips.'.$key))
                .'<span class="adm-chip__count'.$tone.'">'.AdminUi::integer($result['counts'][$key]).'</span></a>';
        }

        $sorts = '';
        foreach (PlatformCustomerList::SORTS as $sort) {
            if ($sort === 'volume' && ! $canPayments) {
                continue;
            }
            $sorts .= '<option value="'.$sort.'"'.($result['sort'] === $sort ? ' selected' : '').'>'.e(__('platform.customers.toolbar.sort_'.$sort)).'</option>';
        }

        $hidden = '';
        foreach (['status', 'mp'] as $field) {
            if ($result[$field] !== '') {
                $hidden .= '<input type="hidden" name="'.$field.'" value="'.e($result[$field]).'">';
            }
        }

        return LegacyView::render('admin/components/table_toolbar', [
            'action' => e(route('platform.customers.index')),
            'search_label' => e(__('platform.customers.toolbar.search_label')),
            'search_placeholder' => e(__('platform.customers.toolbar.search_placeholder')),
            'submit' => e(__('platform.customers.toolbar.submit')),
            'q' => e($result['q']),
            'autofocus' => $result['q'] !== '' ? 'autofocus' : '',
            'hidden' => $hidden,
            'chips_label' => e(__('platform.customers.toolbar.filters')),
            'chips' => $chips,
            'sort_label' => e(__('platform.customers.toolbar.sort')),
            'sorts' => $sorts,
            'clear' => $result['status'] !== '' || $result['mp'] !== '' || $result['q'] !== '' ? $clear : '',
        ]);
    }

    private function row(Customer $customer, bool $canPayments): string
    {
        $link = e(route('platform.customers.show', $customer->id));
        $contact = array_filter([PersonalData::maskEmail($customer->email), PersonalData::maskPhone($customer->phone)]);
        $dateFormat = __('common.date_format');

        $cells = '<td data-label="'.e(__('platform.customers.table.owner')).'"><a class="adm-rl__link" href="'.$link.'"><strong>'.e($customer->name).'</strong></a>'
            .'<span class="adm-cell-sub">#'.$customer->id.($customer->isBlocked() ? ' · '.AdminUi::badge('rejected', __('platform.customers.status.blocked')) : '').'</span></td>'
            .'<td data-label="'.e(__('platform.customers.table.contact')).'">'.implode('', array_map(fn ($value) => '<span class="adm-cell-sub">'.e($value).'</span>', $contact)).'</td>'
            .'<td class="is-num" data-label="'.e(__('platform.customers.table.raffles')).'">'
            .e(__('platform.customers.table.raffles_value', ['total' => AdminUi::integer((int) $customer->raffles_count), 'active' => AdminUi::integer((int) $customer->active_raffles_count)])).'</td>'
            .($canPayments ? '<td class="is-num" data-label="'.e(__('platform.customers.table.volume')).'">'.e(Money::format((float) $customer->approved_volume, NumberPayment::CURRENCY)).'</td>' : '')
            .'<td data-label="'.e(__('platform.customers.table.mp')).'">'.$this->mercadoPagoBadge($customer).'</td>'
            .'<td data-label="'.e(__('platform.customers.table.created')).'">'.e($customer->created_at?->translatedFormat($dateFormat) ?? '').'</td>'
            .'<td data-label="'.e(__('platform.customers.table.last_login')).'">'.e($customer->last_login_at?->translatedFormat($dateFormat) ?? __('platform.customers.table.never')).'</td>';

        return '<tr>'.$cells.'</tr>';
    }

    /** MP conectado / erro / sem MP. Usa a flag mp_connected da lista, ou o model no detalhe (o token nunca é exibido). */
    private function mercadoPagoBadge(Customer $customer): string
    {
        $connected = array_key_exists('mp_connected', $customer->getAttributes())
            ? (int) $customer->getAttribute('mp_connected') === 1
 : $customer->hasMercadoPagoConnected();
        $tokenError = array_key_exists('mp_error_at', $customer->getAttributes())
            ? $customer->getAttribute('mp_error_at') !== null
            : $customer->hasMercadoPagoTokenError();

        return match (true) {
            $tokenError => AdminUi::badge('rejected', __('platform.customers.mp.error')),
            $connected => AdminUi::badge('paid', __('platform.customers.mp.connected')),
            default => AdminUi::badge('expired', __('platform.customers.mp.none')),
        };
    }

    private function statusBadges(Customer $owner): string
    {
        return $owner->isBlocked()
            ? AdminUi::badge('rejected', __('platform.customers.status.blocked'))
            : AdminUi::badge('active', __('platform.customers.status.active'));
    }

    /**
     * @param  array{raffle_counts: array{total: int, active: int}, volume: float|null, fees_total: float|null}  $data
     */
    private function detailKpis(array $data): string
    {
        $kpis = AdminUi::kpi([
            'label' => e(__('platform.customers.detail.kpi.raffles')),
            'value' => AdminUi::integer($data['raffle_counts']['total']),
            'raw' => $data['raffle_counts']['total'],
            'icon' => 'bi-ticket-detailed',
            'hint' => e(trans_choice('platform.customers.detail.kpi.active', $data['raffle_counts']['active'], ['count' => AdminUi::integer($data['raffle_counts']['active'])])),
        ]);

        if ($data['volume'] !== null) {
            $kpis .= AdminUi::kpi([
                'label' => e(__('platform.customers.detail.kpi.volume')),
                'value' => e(Money::format($data['volume'], NumberPayment::CURRENCY)),
                'raw' => $data['volume'],
                'format' => 'money',
                'currency' => NumberPayment::CURRENCY,
                'icon' => 'bi-graph-up-arrow',
            ]);
        }

        if ($data['fees_total'] !== null) {
            $kpis .= AdminUi::kpi([
                'label' => e(__('platform.customers.detail.kpi.fees')),
                'value' => e(Money::format($data['fees_total'], PlatformSetting::FEE_CURRENCY)),
                'raw' => $data['fees_total'],
                'format' => 'money',
                'currency' => PlatformSetting::FEE_CURRENCY,
                'icon' => 'bi-cash-coin',
            ]);
        }

        return '<section class="adm-kpis" aria-label="'.e(__('platform.customers.detail.kpi.region')).'">'.$kpis.'</section>';
    }

    /** Dados completos (só no detalhe). */
    private function profileCard(Customer $owner): string
    {
        $datetime = __('common.datetime_format');
        $items = [
            'id' => '#'.$owner->id,
            'email' => $owner->email ?: '—',
            'phone' => $owner->phone ? $owner->formattedPhone() : '—',
            'locale' => (string) ($owner->locale ?: '—'),
            'created' => $owner->created_at?->translatedFormat($datetime) ?? '—',
            'last_login' => $owner->last_login_at?->translatedFormat($datetime) ?? __('platform.customers.table.never'),
        ];

        if ($owner->isBlocked()) {
            $items['blocked_at'] = $owner->blocked_at->translatedFormat($datetime);
            $items['blocked_reason'] = (string) $owner->blocked_reason;
        }

        return $this->card('adm-customer-profile', 'bi-person-circle', __('platform.customers.detail.profile.title'), $this->definitionList('profile', $items));
    }

    /** Status da conexão, sem tokens: conectado / erro (desde) / sem conexão. */
    private function mercadoPagoCard(Customer $owner): string
    {
        $items = ['status' => ''];
        $account = $owner->mercadoPagoAccount;
        if ($owner->mercadoPagoAccountId() !== null) {
            $items['account'] = (string) $owner->mercadoPagoAccountId();
        }
        if ($owner->mercadoPagoTokenErrorAt() !== null) {
            $items['error_since'] = $owner->mercadoPagoTokenErrorAt()->translatedFormat(__('common.datetime_format'));
        }
        if ($owner->hasMercadoPagoConnected() && $account?->token_expires_at !== null) {
            $items['expires'] = $account->token_expires_at->translatedFormat(__('common.datetime_format'));
        }

        return $this->card('adm-customer-mp', 'bi-plug', __('platform.customers.detail.mp.title'),
            $this->definitionList('mp', $items, ['status' => $this->mercadoPagoBadge($owner)]));
    }

    /**
     * @param  array<string, string>  $items  chave (rótulo em platform.customers.detail.{group}.{chave}) => texto puro
     * @param  array<string, string>  $html  chave => HTML confiável (substitui o texto)
     */
    private function definitionList(string $group, array $items, array $html = []): string
    {
        $rows = '';
        foreach ($items as $key => $value) {
            $rows .= '<div class="adm-dl__row"><dt>'.e(__('platform.customers.detail.'.$group.'.'.$key)).'</dt><dd>'.($html[$key] ?? e($value)).'</dd></div>';
        }

        return '<dl class="adm-dl">'.$rows.'</dl>';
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

    /** @param  Collection<int, Raffle>  $raffles */
    private function rafflesSection(Collection $raffles): string
    {
        $rows = '';
        foreach ($raffles as $raffle) {
            $counts = $raffle->numberCounts();
            $status = AdminUi::raffleBadgeKey($raffle);
            $title = '<strong>'.e($raffle->title).'</strong>';
            $rows .= '<tr>'
                .'<td data-label="'.e(__('platform.customers.detail.raffles.raffle')).'">'
                .(Route::has('platform.raffles.show') ? '<a class="adm-rl__link" href="'.e(route('platform.raffles.show', $raffle->id)).'">'.$title.'</a>' : $title)
                .'<span class="adm-cell-sub">#'.$raffle->id.'</span></td>'
                .'<td data-label="'.e(__('platform.customers.detail.raffles.status')).'">'.AdminUi::badge($status).'</td>'
                .'<td class="is-num" data-label="'.e(__('platform.customers.detail.raffles.sold')).'">'.AdminUi::integer($counts['paid']).' / '.AdminUi::integer((int) $raffle->total_numbers).'</td>'
                .'<td data-label="'.e(__('platform.customers.detail.raffles.created')).'">'.e($raffle->created_at?->translatedFormat(__('common.date_format')) ?? '').'</td>'
                .'</tr>';
        }

        return $this->card('adm-customer-raffles', 'bi-ticket-detailed', __('platform.customers.detail.raffles.title'), $rows === ''
            ? '<p class="adm-muted-note">'.e(__('platform.customers.detail.raffles.empty')).'</p>'
            : '<table class="adm-table adm-table--compact adm-table--stack"><thead><tr>'
                .'<th scope="col">'.e(__('platform.customers.detail.raffles.raffle')).'</th>'
                .'<th scope="col">'.e(__('platform.customers.detail.raffles.status')).'</th>'
                .'<th scope="col" class="is-num">'.e(__('platform.customers.detail.raffles.sold')).'</th>'
                .'<th scope="col">'.e(__('platform.customers.detail.raffles.created')).'</th>'
                .'</tr></thead><tbody>'.$rows.'</tbody></table>');
    }

    /** @param  Collection<int, NumberPayment>  $payments */
    private function paymentsSection(Collection $payments): string
    {
        $rows = '';
        foreach ($payments as $payment) {
            $issue = $payment->issue ? ' '.AdminUi::badge('rejected', __('platform.customers.detail.payments.issue')) : '';
            $rows .= '<tr>'
                .'<td data-label="'.e(__('platform.customers.detail.payments.raffle')).'"><strong>'.e($payment->raffle?->title ?? __('platform.dashboard.removed')).'</strong>'
                .'<span class="adm-cell-sub">'.e($payment->customer?->name ?? '').'</span></td>'
                .'<td data-label="'.e(__('platform.customers.detail.payments.status')).'">'.AdminUi::badge(AdminUi::paymentStatus((string) $payment->status)).$issue.'</td>'
                .'<td class="is-num" data-label="'.e(__('platform.customers.detail.payments.amount')).'">'.e(Money::format((float) $payment->amount, NumberPayment::CURRENCY)).'</td>'
                .'<td data-label="'.e(__('platform.customers.detail.payments.date')).'">'.e($payment->created_at?->translatedFormat(__('common.datetime_format')) ?? '').'</td>'
                .'</tr>';
        }

        return $this->card('adm-customer-payments', 'bi-credit-card', __('platform.customers.detail.payments.title'), $rows === ''
            ? '<p class="adm-muted-note">'.e(__('platform.customers.detail.payments.empty')).'</p>'
            : '<table class="adm-table adm-table--compact adm-table--stack"><thead><tr>'
                .'<th scope="col">'.e(__('platform.customers.detail.payments.raffle')).'</th>'
                .'<th scope="col">'.e(__('platform.customers.detail.payments.status')).'</th>'
                .'<th scope="col" class="is-num">'.e(__('platform.customers.detail.payments.amount')).'</th>'
                .'<th scope="col">'.e(__('platform.customers.detail.payments.date')).'</th>'
                .'</tr></thead><tbody>'.$rows.'</tbody></table>');
    }

    /** @param  list<array{transaction: Transaction, amount: float}>  $fees */
    private function feesSection(array $fees): string
    {
        $rows = '';
        foreach ($fees as $fee) {
            $rows .= '<tr>'
                .'<td data-label="'.e(__('platform.customers.detail.fees.raffle')).'"><strong>'.e($fee['transaction']->raffle?->title ?? __('platform.dashboard.removed')).'</strong></td>'
                .'<td data-label="'.e(__('platform.customers.detail.fees.date')).'">'.e($fee['transaction']->created_at?->translatedFormat(__('common.datetime_format')) ?? '').'</td>'
                .'<td class="is-num" data-label="'.e(__('platform.customers.detail.fees.amount')).'">'.e(Money::format($fee['amount'], PlatformSetting::FEE_CURRENCY)).'</td>'
                .'</tr>';
        }

        return $this->card('adm-customer-fees', 'bi-cash-coin', __('platform.customers.detail.fees.title'), $rows === ''
            ? '<p class="adm-muted-note">'.e(__('platform.customers.detail.fees.empty')).'</p>'
            : '<table class="adm-table adm-table--compact adm-table--stack"><thead><tr>'
                .'<th scope="col">'.e(__('platform.customers.detail.fees.raffle')).'</th>'
                .'<th scope="col">'.e(__('platform.customers.detail.fees.date')).'</th>'
                .'<th scope="col" class="is-num">'.e(__('platform.customers.detail.fees.amount')).'</th>'
                .'</tr></thead><tbody>'.$rows.'</tbody></table>');
    }

    /** Linha do tempo da auditoria sobre o dono (quem, o quê, quando, motivo). */
    private function auditSection(Collection $logs): string
    {
        $items = '';
        foreach ($logs as $log) {
            /** @var PlatformAuditLog $log */
            $label = PlatformAudit::label($log->action);
            $reason = data_get($log->changes, 'after.reason') ?? data_get($log->changes, 'reason');
            $note = is_string($reason) && $reason !== '' ? '<span class="adm-cell-sub">'.e(__('platform.customers.detail.audit.reason', ['reason' => $reason])).'</span>' : '';
            $fields = array_keys((array) data_get($log->changes, 'after', []));
            $changed = $log->action === 'customer.updated' && $fields !== []
                ? '<span class="adm-cell-sub">'.e(__('platform.customers.detail.audit.fields', ['fields' => implode(', ', array_map(fn ($field) => __('platform.customers.edit.'.$field), $fields))])).'</span>'
                : '';

            $items .= '<li class="adm-timeline__item">'
                .'<span class="adm-timeline__icon" aria-hidden="true"><i class="bi bi-clock-history"></i></span>'
                .'<div class="adm-timeline__body">'
                .'<p class="adm-timeline__text"><strong>'.e($label).'</strong> · '.e($log->admin?->name ?? __('platform.customers.detail.audit.system')).'</p>'
                .$note.$changed
                .'<time class="adm-timeline__date adm-num" datetime="'.e($log->created_at?->toIso8601String() ?? '').'">'.e($log->created_at?->translatedFormat(__('common.datetime_format')) ?? '').'</time>'
                .'</div></li>';
        }

        return $this->card('adm-customer-audit', 'bi-clock-history', __('platform.customers.detail.audit.title'), $items === ''
            ? '<p class="adm-muted-note">'.e(__('platform.customers.detail.audit.empty')).'</p>'
            : '<ol class="adm-timeline">'.$items.'</ol>');
    }

    /** Ações do papel com platform.customers.manage (formulários nos templates, com CSRF e confirmação). */
    private function manageSection(Customer $owner): string
    {
        $forms = LegacyView::render('platform/modules/customers/actions/edit', [
            'action' => e(route('platform.customers.update', $owner->id)),
            'name' => e($owner->name),
            'email' => e((string) $owner->email),
            'phone' => e((string) $owner->phone),
        ]);

        $forms .= $owner->isBlocked()
            ? LegacyView::render('platform/modules/customers/actions/unblock', ['action' => e(route('platform.customers.unblock', $owner->id))])
            : LegacyView::render('platform/modules/customers/actions/block', ['action' => e(route('platform.customers.block', $owner->id))]);

        if (! blank($owner->email)) {
            $forms .= LegacyView::render('platform/modules/customers/actions/password', [
                'action' => e(route('platform.customers.password', $owner->id)),
                'email' => e(PersonalData::maskEmail($owner->email)),
            ]);
        }

        if ($owner->hasMercadoPagoConnected() || $owner->hasMercadoPagoTokenError()) {
            $forms .= LegacyView::render('platform/modules/customers/actions/disconnect', [
                'action' => e(route('platform.customers.mercadopago.disconnect', $owner->id)),
            ]);
        }

        return $this->card('adm-customer-actions', 'bi-shield-lock', __('platform.customers.detail.manage.title'), '<div class="adm-actions-list">'.$forms.'</div>');
    }
}
