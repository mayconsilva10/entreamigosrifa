<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\ReserveNumbersRequest;
use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Services\AdminDashboard;
use App\Services\AdminRaffleList;
use App\Services\AdminRaffleManage;
use App\Services\AdminRafflePayments;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\Gateways\PaymentGateways;
use App\Services\LoteriaFederal;
use App\Services\NumberPaymentSync;
use App\Services\RaffleNumbers;
use App\Services\ReleaseFee;
use App\Support\AdminUi;
use App\Support\LegacyView;
use App\Support\Media;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Gestão das rifas do dono (painel /admin/sortition — a URL mantém o nome legado).
 */
class RaffleController extends PanelController
{
    /** Tamanho máximo do código do link de compartilhamento. */
    public const SHARE_CODE_MAX = 100;

    /** Tamanho máximo de cada foto do prêmio (KB) — validado também no navegador. */
    public const PHOTO_MAX_KB = 5120;

    /** Quantidade máxima de números por rifa. */
    public const NUMBERS_MAX = 100000;

    /** Colunas do modelo da rifa e das configurações avançadas (gravadas pelo form e copiadas ao duplicar). */
    private const MODEL_SETTINGS = [
        'selection_mode', 'allow_random', 'min_per_order', 'max_per_order', 'reservation_minutes',
        'require_email', 'show_progress', 'show_participants', 'show_ranking', 'show_purchase_alerts', 'show_raised',
    ];

    private const BOOLEAN_SETTINGS = ['allow_random', 'require_email', 'show_progress', 'show_participants', 'show_ranking', 'show_purchase_alerts', 'show_raised'];

    public function __construct(private RaffleNumbers $raffleNumbers) {}

    private function status(Request $request): string
    {
        $types = [
            'created' => 'success', 'updated' => 'success', 'deleted' => 'success', 'created_winner' => 'success',
            'deleted_winner' => 'success', 'duplicate_register_winner' => 'danger', 'number_exceeded' => 'danger',
            'winner_not_exists' => 'danger', 'no_delete_status_dif' => 'danger', 'exists_numbers_selecteds' => 'danger',
            'update_finish_sortition' => 'success', 'mp_approved' => 'success', 'mp_not_approved' => 'danger',
            'numbers_confirmed' => 'success', 'numbers_cancelled' => 'success', 'numbers_assigned' => 'success',
            'numbers_unavailable' => 'danger', 'nothing_changed' => 'danger', 'duplicated' => 'success',
            'numbers_locked_payments' => 'danger', 'numbers_locked_payment' => 'danger',
            'payment_checked_approved' => 'success', 'payment_checked_updated' => 'success', 'payment_checked_unchanged' => 'success',
            'payment_other_account' => 'danger', 'payment_not_checkable' => 'danger',
            'payment_issue_resolved' => 'success', 'payment_issue_not_open' => 'danger',
            'release_suspended' => 'danger', 'coupon_released' => 'success',
        ];

        // Traduções são confiáveis; só mp_not_approved contém HTML (<b>).
        $messages = [];
        foreach ($types as $key => $type) {
            $text = __('admin.raffles.flash.'.$key);
            $messages[$key] = [$type, $key === 'mp_not_approved' ? $text : e($text)];
        }

        return $this->statusMessage($request, $messages);
    }

    /** Minhas Rifas: busca, chips por status com contagem, ordenação e paginação (sem jQuery). */
    public function index(Request $request, AdminRaffleList $list, AdminRafflePayments $payments): string
    {
        $result = $list->search($this->customer(), $request->query());
        $attention = $payments->attentionByRaffle($this->customer());
        $filters = array_filter([
            'status' => $result['status'],
            'q' => $result['q'],
            'sort' => $result['sort'] === 'recent' ? '' : $result['sort'],
        ], fn ($value) => $value !== '');

        $rows = '';
        foreach ($result['items'] as $stats) {
            $rows .= $this->raffleRow($stats, $attention[$stats['raffle']->id] ?? 0);
        }

        $clear = '<a class="adm-btn adm-btn--secondary" href="'.e(url('/admin/sortition')).'"><i class="bi bi-x-circle" aria-hidden="true"></i>'
            .e(__('admin.raffles.toolbar.clear')).'</a>';

        $body = match (true) {
            $rows !== '' => LegacyView::render('admin/modules/sortition/table', ['rows' => $rows]),
            $result['owned'] === 0 => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-ticket-detailed',
                'title' => e(__('admin.raffles.empty.none_title')),
                'text' => e(__('admin.raffles.empty.none_text')),
                'cta' => '<a class="adm-btn adm-btn--primary" href="'.e(url('/admin/sortition/create')).'"><i class="bi bi-plus-lg" aria-hidden="true"></i>'
                    .e(__('admin.raffles.empty.none_cta')).'</a>',
            ]),
            default => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-search',
                'title' => e(__('admin.raffles.empty.filter_title')),
                'text' => e($result['q'] !== '' ? __('admin.raffles.empty.filter_query', ['q' => $result['q']]) : __('admin.raffles.empty.filter_text')),
                'cta' => $clear,
            ]),
        };

        $content = LegacyView::render('admin/modules/sortition/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('admin.nav.raffles')),
                'subtitle' => '<p class="adm-page-header__subtitle">'
                    .e(trans_choice('admin.raffles.subtitle', $result['owned'], ['count' => AdminUi::integer($result['owned'])])).'</p>',
                'actions' => '<a class="adm-btn adm-btn--primary" href="'.e(url('/admin/sortition/create')).'">'
                    .'<i class="bi bi-plus-lg" aria-hidden="true"></i>'.e(__('admin.nav.new_raffle')).'</a>',
            ]),
            'flash' => $this->status($request),
            'release_banner' => $this->releaseBanner(),
            'toolbar' => $result['owned'] === 0 ? '' : $this->toolbar($result, $filters),
            'body' => $body,
            'pagination' => $this->pagination(url('/admin/sortition'), $filters, $result['total'], $result['page'], $result['per_page']),
            'share_base' => e(url('/share').'/'),
            'link_endpoint' => e(url('/api/v1/sortition/newCodeShared')),
            'link_max' => self::SHARE_CODE_MAX,
        ]);

        return $this->panel(__('admin.title.raffles'), $content, 'sortition');
    }

    /**
     * Busca + chips de status (com contagem) + ordenação; tudo via query string (?status=&q=&sort=).
     *
     * @param  array{status: string, q: string, sort: string, counts: array<string, int>}  $result
     * @param  array<string, string>  $filters
     */
    private function toolbar(array $result, array $filters): string
    {
        $chips = '';
        foreach (['all' => '', ...array_combine(array_keys(AdminRaffleList::STATUSES), array_keys(AdminRaffleList::STATUSES))] as $key => $value) {
            $active = $result['status'] === $value;
            $query = array_filter(array_merge($filters, ['status' => $value]), fn ($v) => $v !== '');

            $chips .= '<a class="adm-chip'.($active ? ' is-active' : '').'" href="'.e(url('/admin/sortition').($query ? '?'.http_build_query($query) : '')).'"'
                .($active ? ' aria-current="true"' : '').'>'
                .e(__('admin.raffles.chips.'.$key))
                .'<span class="adm-chip__count">'.AdminUi::integer($result['counts'][$key]).'</span></a>';
        }

        $sorts = '';
        foreach (AdminRaffleList::SORTS as $sort) {
            $sorts .= '<option value="'.$sort.'"'.($result['sort'] === $sort ? ' selected' : '').'>'.e(__('admin.raffles.toolbar.sort_'.$sort)).'</option>';
        }

        $filtered = $result['status'] !== '' || $result['q'] !== '';

        return LegacyView::render('admin/components/table_toolbar', [
            'action' => e(url('/admin/sortition')),
            'search_label' => e(__('admin.raffles.toolbar.search_label')),
            'search_placeholder' => e(__('admin.raffles.toolbar.search_placeholder')),
            'submit' => e(__('admin.raffles.toolbar.submit')),
            'q' => e($result['q']),
            'autofocus' => $result['q'] !== '' ? 'autofocus' : '',
            'hidden' => $result['status'] !== '' ? '<input type="hidden" name="status" value="'.e($result['status']).'">' : '',
            'chips_label' => e(__('admin.raffles.toolbar.filters')),
            'chips' => $chips,
            'sort_label' => e(__('admin.raffles.toolbar.sort_label')),
            'sorts' => $sorts,
            'clear' => $filtered
                ? '<a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.e(url('/admin/sortition')).'"><i class="bi bi-x-circle" aria-hidden="true"></i>'
                    .e(__('admin.raffles.toolbar.clear')).'</a>'
                : '',
        ]);
    }

    /** Item do menu ⋯ (link ou botão). $attrs já escapado. */
    private function menuItem(string $icon, string $label, string $attrs, bool $button = false, bool $danger = false): string
    {
        $tag = $button ? 'button' : 'a';

        return '<li><'.$tag.($button ? ' type="button"' : '').' class="dropdown-item'.($danger ? ' adm-menu__danger' : '').'" '.$attrs.'>'
            .'<i class="bi '.$icon.'" aria-hidden="true"></i>'.e($label).'</'.$tag.'></li>';
    }

    /** @param  array{raffle: Raffle, currency: string, paid: int, reserved: int, free: int, total: int, percent: int, paid_amount: float, reserved_amount: float}  $stats */
    private function raffleRow(array $stats, int $paymentIssues = 0): string
    {
        $raffle = $stats['raffle'];
        $photo = $raffle->photosList()[0] ?? null;
        $shareUrl = url('/share/'.$raffle->share_code);
        $total = max(1, $stats['total']);
        // Mesma regra do destroy(): só rifa aguardando liberação e sem números escolhidos.
        $deletable = $raffle->status === Raffle::STATUS_AWAITING_PAYMENT && $stats['paid'] + $stats['reserved'] === 0;
        $winnersLink = 'href="'.e(url('/admin/sortition/'.$raffle->id.'/winnerLottery')).'"';

        $menu = $this->menuItem('bi-share', __('admin.raffles.menu.share'), '@click="openDialog(\'share\', $el)"', button: true)
            .$this->menuItem('bi-link-45deg', __('admin.raffles.menu.edit_link'), '@click="openDialog(\'link\', $el)"', button: true)
            .$this->menuItem('bi-eye', __('admin.raffles.menu.view'), 'href="'.e(url('/admin/sortition/viewSortition/'.$raffle->share_code)).'" target="_blank" rel="noopener" data-preview-link')
            .'<li><hr class="dropdown-divider"></li>'
            .$this->menuItem('bi-pencil', __('admin.raffles.menu.edit'), 'href="'.e(url('/admin/sortition/'.$raffle->id.'/edit')).'"')
            .'<li><form method="post" action="'.e(url('/admin/sortition/'.$raffle->id.'/duplicate')).'">'.csrf_field()
                .'<button type="submit" class="dropdown-item"><i class="bi bi-files" aria-hidden="true"></i>'.e(__('admin.raffles.menu.duplicate')).'</button>'
                .'</form></li>'
            .match ($raffle->status) {
                Raffle::STATUS_AWAITING_PAYMENT => $this->menuItem('bi-credit-card', __('admin.raffles.menu.pay'), 'href="'.e(url('/admin/'.$raffle->id.'/checkout')).'"'),
                Raffle::STATUS_ACTIVE => $this->menuItem('bi-flag', __('admin.raffles.menu.finish'), $winnersLink),
                default => $this->menuItem('bi-trophy', __('admin.raffles.menu.winners'), $winnersLink),
            }
        .($deletable
            ? '<li><hr class="dropdown-divider"></li>'.$this->menuItem('bi-trash', __('admin.raffles.menu.delete'), '@click="openDialog(\'delete\', $el)"', button: true, danger: true)
            : '');

        $pendingText = e(trans_choice('admin.raffles.row.pending', $stats['reserved'], ['count' => AdminUi::integer($stats['reserved'])]));
        $pending = $stats['reserved'] > 0
            ? '<a class="adm-badge adm-badge--pending adm-badge--link" href="'.e(url('/admin/sortition/'.$raffle->id.'/list')).'" title="'.$pendingText.'">'
                .'<i class="bi bi-hourglass-split" aria-hidden="true"></i>'.AdminUi::integer($stats['reserved'])
                .'<span class="visually-hidden"> '.$pendingText.'</span></a>'
            : '<span class="adm-rl__none" title="'.e(__('admin.raffles.row.no_pending')).'"><span aria-hidden="true">—</span>'
                .'<span class="visually-hidden">'.e(__('admin.raffles.row.no_pending')).'</span></span>';

        $issuesText = e(trans_choice('admin.manage.payments.attention_count', $paymentIssues, ['count' => AdminUi::integer($paymentIssues)]));
        $issues = $paymentIssues > 0
            ? ' <a class="adm-badge adm-badge--danger adm-badge--link" href="'.e(url($this->manageUrl($raffle->id, ['tab' => 'payments', 'payments' => AdminRafflePayments::FILTER_ATTENTION]))).'" title="'.$issuesText.'">'
                .'<i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>'.AdminUi::integer($paymentIssues)
                .'<span class="visually-hidden"> '.$issuesText.'</span></a>'
            : '';

        // Rifa aguardando liberação (e não suspensa): o botão principal leva direto ao pagamento
        $payable = $this->isPayable($raffle);
        $manageUrl = url('/admin/sortition/'.$raffle->id.'/listSortition');
        $releaseAmount = $payable ? $this->releaseAmountLabel($raffle) : '';

        $primaryAction = $payable
            ? '<a class="adm-btn adm-btn--primary adm-btn--sm adm-rl__manage adm-rl__pay" href="'.e(url('/admin/'.$raffle->id.'/checkout')).'"'
                .' aria-label="'.$this->placeholderSafe(__('admin.raffles.row.pay_label', ['title' => $raffle->title, 'amount' => $releaseAmount])).'">'
                .'<i class="bi bi-credit-card" aria-hidden="true"></i>'.e(__('admin.raffles.row.pay', ['amount' => $releaseAmount])).'</a>'
                .'<a class="adm-icon-btn adm-rl__more" href="'.e($manageUrl).'" aria-label="'.$this->placeholderSafe(__('admin.raffles.row.manage_label', ['title' => $raffle->title])).'"'
                .' title="'.e(__('admin.raffles.row.manage')).'"><i class="bi bi-sliders" aria-hidden="true"></i></a>'
            : '<a class="adm-btn adm-btn--primary adm-btn--sm adm-rl__manage" href="'.e($manageUrl).'">'
                .'<i class="bi bi-sliders" aria-hidden="true"></i>'.e(__('admin.raffles.row.manage')).'</a>';

        return LegacyView::render('admin/modules/sortition/row', [
            // Antes do título: um título com "{{issues}}" não pode receber o badge
            'issues' => $issues,
            'primary_action' => $primaryAction,
            'release_hint' => $payable
                ? '<span class="adm-rl__sub">'.e(__('admin.raffles.row.release_fee', ['amount' => $releaseAmount])).'</span>'
                : '',
            'id' => $raffle->id,
            'title' => e($raffle->title),
            'code' => e($raffle->share_code),
            'url' => e($shareUrl),
            'short_url' => e(preg_replace('#^https?://#', '', $shareUrl)),
            'preview_base' => e(url('/admin/sortition/viewSortition').'/'),
            'photo' => e(Media::exists($photo) ? Media::url($photo) : url('storage/images/system/default-placeholder.png')),
            'manage' => e($manageUrl),
            'copy_label' => e(__('admin.raffles.row.copy_link', ['title' => $raffle->title])),
            'more_label' => e(__('admin.raffles.row.more', ['title' => $raffle->title])),
            'badge' => AdminUi::badge(AdminUi::raffleBadgeKey($raffle)),
            'price' => e($raffle->formatMoney((float) $raffle->number_price)),
            'sold' => AdminUi::integer($stats['paid']),
            'total' => AdminUi::integer($stats['total']),
            'paid_pct' => round($stats['paid'] * 100 / $total, 2),
            'reserved_pct' => round($stats['reserved'] * 100 / $total, 2),
            'bar_label' => e(__('admin.raffles.row.sold_label', [
                'paid' => AdminUi::integer($stats['paid']),
                'reserved' => AdminUi::integer($stats['reserved']),
                'free' => AdminUi::integer($stats['free']),
            ])),
            'pending' => $pending,
            'draw_date' => e($raffle->draw_date ? $raffle->draw_date->translatedFormat(__('common.datetime_format')) : __('admin.raffles.row.no_date')),
            'draw_relative' => $raffle->draw_date && $raffle->status !== Raffle::STATUS_FINISHED
                ? '<span class="adm-rl__sub">'.e(AdminUi::drawWhen($raffle->draw_date)).'</span>'
                : '',
            'menu' => $menu,
        ]);
    }

    public function create(Request $request): string
    {
        return $this->panel(__('admin.title.raffles'), $this->formPage($request, null), 'sortition');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateForm($request, null);
        $customerId = $this->customer()->id;

        Raffle::query()->create([
            'share_code' => rand(100000, 900000).date('YmdHi').$customerId,
            'customer_id' => $customerId,
            'number_price' => $data['price'],
            'title' => $data['title'],
            'description' => $data['description'] ?? '',
            'draw_rules' => $data['draw_rules'] ?? '',
            'photos' => json_encode($this->uploadPhotos($request)),
            'status' => Raffle::STATUS_AWAITING_PAYMENT,
            'total_numbers' => (int) $data['generated_numbers'],
            'draw_date' => $data['date_sortition'] ?? null,
            ...$this->modelSettings($data, null),
        ]);

        return redirect('/admin/sortition?status=created');
    }

    /**
     * Duplica uma rifa do dono como ponto de partida para uma nova: copia prêmio, textos, preço, quantidade
     * de números e fotos. A cópia nasce aguardando liberação, com todos os números livres, sem ganhadores
     * e sem data de sorteio; em seguida abre a edição para o dono revisar.
     */
    public function duplicate(int $raffleId): RedirectResponse
    {
        $source = $this->ownedRaffle($raffleId);
        if (! $source) {
            return redirect('/admin/sortition');
        }

        $customerId = $this->customer()->id;
        $total = max(1, (int) $source->total_numbers);
        $suffix = ' '.__('admin.raffles.copy_suffix');

        $photos = collect($source->photosList())
            ->map(fn ($path) => Media::copy($path, 'photos'))
            ->filter()
            ->values()
            ->all();

        $copy = Raffle::query()->create([
            'share_code' => rand(100000, 900000).date('YmdHi').$customerId,
            'customer_id' => $customerId,
            'number_price' => $source->number_price,
            'currency' => $source->currency,
            'title' => mb_substr($source->title, 0, 255 - mb_strlen($suffix)).$suffix,
            'description' => $source->description ?? '',
            'draw_rules' => $source->draw_rules ?? '',
            'photos' => json_encode($photos),
            'status' => Raffle::STATUS_AWAITING_PAYMENT,
            'total_numbers' => $total,
            'draw_date' => null,
            ...$source->only(self::MODEL_SETTINGS),
        ]);

        return redirect('/admin/sortition/'.$copy->id.'/edit?status=duplicated');
    }

    public function edit(Request $request, int $raffleId): RedirectResponse|string
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle) {
            return redirect('/admin/sortition');
        }

        return $this->panel(__('admin.title.raffles'), $this->formPage($request, $raffle), 'sortition');
    }

    /**
     * Formulário de criação/edição: seções numeradas (prêmio, números e preço, sorteio), resumo ao vivo,
     * fotos com drag & drop e erros do servidor ao lado de cada campo (old() + bag de erros da sessão).
     */
    private function formPage(Request $request, ?Raffle $raffle): string
    {
        $editing = $raffle !== null;
        $errors = session('errors')?->getBag('default');
        $locked = $editing && $raffle->status !== Raffle::STATUS_AWAITING_PAYMENT;
        $currency = $raffle?->currency ?: (string) config('rifa.default_currency', 'BRL');
        [$decimal, $thousands] = Money::separators();
        $draft = $editing ? [] : $this->draftFromQuery($request);

        $priceValue = Money::parse((string) $request->old('price', $editing ? number_format((float) $raffle->number_price, 2, '.', '') : ($draft['price'] ?? '')));
        $drawDate = (string) $request->old('date_sortition', $raffle?->draw_date?->format('Y-m-d\TH:i') ?? '');
        $now = now()->format('Y-m-d\TH:i');
        $total = $locked ? (int) $raffle->total_numbers : (int) $request->old('generated_numbers', $raffle?->total_numbers ?? ($draft['numbers'] ?? 0));
        $mercadoPago = $this->ownerUsesMercadoPago();
        $settings = $this->formSettings($request, $raffle, $mercadoPago);

        $vars = [
            'header' => $this->formHeader($raffle).$this->status($request).($draft !== [] ? $this->draftNotice() : ''),
            'raffle_title' => e((string) $request->old('title', $raffle?->title ?? ($draft['title'] ?? ''))),
            'description' => e((string) $request->old('description', $raffle?->description ?? '')),
            'draw_rules' => e((string) $request->old('draw_rules', $raffle?->draw_rules ?? '')),
            'generated_numbers' => $total > 0 ? $total : '',
            'numbers_locked' => $locked ? 'readonly aria-readonly="true"' : '',
            'price_locked' => $locked ? 'readonly aria-readonly="true"' : '',
            'numbers_max' => self::NUMBERS_MAX,
            'price' => $priceValue === null ? '' : number_format($priceValue, 2, $decimal, $thousands),
            'currency_symbol' => e(Money::symbol($currency)),
            'decimal_sep' => e($decimal),
            'date_sortition' => e($drawDate),
            // Na edição, uma data já passada continua válida (o mínimo só impede datas novas no passado).
            'min_date' => $drawDate !== '' && $drawDate < $now ? e($drawDate) : $now,
            'submit_label' => e(__($editing ? 'admin.raffle_form.save' : 'admin.raffle_form.create')),
            'cancel_url' => e(url($editing ? '/admin/sortition/'.$raffle->id.'/listSortition' : '/admin/sortition')),
            'max_kb' => self::PHOTO_MAX_KB,
            'max_mb' => self::PHOTO_MAX_KB / 1024,
            'mode_pick_checked' => $settings['selection_mode'] === Raffle::MODE_PICK ? 'checked' : '',
            'mode_random_checked' => $settings['selection_mode'] === Raffle::MODE_RANDOM ? 'checked' : '',
            'min_per_order' => $settings['min_per_order'],
            'max_per_order' => $settings['max_per_order'] ?? '',
            'require_email_locked' => $mercadoPago ? 'disabled aria-disabled="true"' : '',
            'expiration_options' => $this->expirationOptions($settings['reservation_minutes']),
        ];
        foreach (self::BOOLEAN_SETTINGS as $field) {
            $vars[$field.'_checked'] = $settings[$field] ? 'checked' : '';
        }

        $fields = ['title', 'generated_numbers', 'price', 'date_sortition', 'description', 'draw_rules', 'photos', ...self::MODEL_SETTINGS];
        foreach ($fields as $field) {
            $message = $errors?->first($field === 'photos' ? 'photos*' : $field) ?: '';
            $vars['err_'.$field] = $message === '' ? ''
                : '<p class="adm-field__error" id="'.$field.'-error"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i>'.e($message).'</p>';
            $vars['inv_'.$field] = $message === '' ? '' : 'aria-invalid="true"';
            $vars['desc_'.$field] = $message === '' ? '' : ' '.$field.'-error';
        }

        $json = json_encode([
            'editing' => $editing,
            'locked' => $locked,
            'showFee' => ! $editing || $raffle->status === Raffle::STATUS_AWAITING_PAYMENT,
            ...PlatformSetting::releaseFeeRule(),
            'currency' => $currency,
            'decimal' => $decimal,
            'thousands' => $thousands,
            'maxKb' => self::PHOTO_MAX_KB,
            'hasErrors' => $errors !== null && $errors->any(),
            'photos' => $editing ? $this->photoItems($raffle) : [],
            'deleteUrl' => $editing ? url('/admin/sortition/'.$raffle->id.'/deleteImageSortition') : '',
            'mercadoPago' => $mercadoPago,
            'settings' => $settings,
            'expirationOptions' => Raffle::EXPIRATION_OPTIONS,
            'maxNumbersPerOrder' => ReserveNumbersRequest::MAX_NUMBERS,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

        // Por último: textos do usuário com "{{...}}" não podem ser trocados por outras variáveis da view.
        $vars['data'] = str_replace('{{', '{\u007b', (string) $json);

        return LegacyView::render('admin/modules/sortition/form', $vars);
    }

    /**
     * Valores do modelo/configurações avançadas para o form: old() → rifa → default. Com Mercado Pago o e-mail do colaborador aparece obrigatório.
     *
     * @return array{selection_mode: string, allow_random: bool, min_per_order: int, max_per_order: ?int, reservation_minutes: ?int, require_email: bool, show_progress: bool, show_participants: bool, show_ranking: bool, show_purchase_alerts: bool, show_raised: bool}
     */
    private function formSettings(Request $request, ?Raffle $raffle, bool $mercadoPago): array
    {
        $current = $raffle ?? new Raffle;
        $value = fn (string $field): mixed => $request->session()->hasOldInput($field)
            ? $request->old($field)
            : $current->getAttribute($field);

        $flags = [];
        foreach (self::BOOLEAN_SETTINGS as $field) {
            $flags[$field] = filter_var($value($field), FILTER_VALIDATE_BOOLEAN);
        }

        $mode = (string) $value('selection_mode');
        $minutes = filter_var($value('reservation_minutes'), FILTER_VALIDATE_INT);
        $max = filter_var($value('max_per_order'), FILTER_VALIDATE_INT);
        $min = filter_var($value('min_per_order'), FILTER_VALIDATE_INT);

        return [
            'selection_mode' => in_array($mode, Raffle::MODES, true) ? $mode : Raffle::MODE_PICK,
            'allow_random' => $flags['allow_random'],
            'min_per_order' => $min === false ? 1 : max(1, $min),
            'max_per_order' => $max === false ? null : $max,
            'reservation_minutes' => in_array($minutes, Raffle::EXPIRATION_OPTIONS, true) ? $minutes : null,
            'require_email' => $mercadoPago || $flags['require_email'],
            'show_progress' => $flags['show_progress'],
            'show_participants' => $flags['show_participants'],
            'show_ranking' => $flags['show_ranking'],
            'show_purchase_alerts' => $flags['show_purchase_alerts'],
            'show_raised' => $flags['show_raised'],
        ];
    }

    /**
     * Opções do select de expiração da reserva (Raffle::EXPIRATION_OPTIONS), com a atual marcada.
     */
    private function expirationOptions(?int $selected): string
    {
        $html = '';
        foreach (Raffle::EXPIRATION_OPTIONS as $minutes) {
            $label = __('admin.raffle_form.advanced.expiration_options.'.($minutes ?? 'none'));
            $html .= '<option value="'.($minutes ?? '').'"'.($minutes === $selected ? ' selected' : '').'>'.e($label).'</option>';
        }

        return $html;
    }

    /**
     * Rascunho montado no simulador da home (?title=&numbers=&price=). Valores fora das regras são ignorados.
     *
     * @return array{title?: string, numbers?: int, price?: string}
     */
    private function draftFromQuery(Request $request): array
    {
        $draft = [];

        $title = trim(mb_substr((string) $request->query('title', ''), 0, 255));
        if ($title !== '') {
            $draft['title'] = $title;
        }

        $numbers = filter_var($request->query('numbers'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::NUMBERS_MAX]]);
        if ($numbers !== false) {
            $draft['numbers'] = $numbers;
        }

        $price = Money::parse((string) $request->query('price', ''));
        if ($price !== null && $price > 0) {
            $draft['price'] = number_format($price, 2, '.', '');
        }

        return $draft;
    }

    private function draftNotice(): string
    {
        return LegacyView::render('admin/components/notice', [
            'tone' => 'paid',
            'role' => 'status',
            'icon' => 'bi-magic',
            'message' => e(__('admin.raffle_form.draft_notice')),
        ]);
    }

    private function formHeader(?Raffle $raffle): string
    {
        $title = $raffle ? __('admin.raffle_form.edit_title') : __('admin.raffle_form.create_title');
        $breadcrumb = '<nav class="adm-breadcrumb" aria-label="'.e(__('admin.manage.breadcrumb')).'">'
            .'<a href="'.e(url('/admin/sortition')).'">'.e(__('admin.nav.raffles')).'</a>'
            .($raffle ? '<i class="bi bi-chevron-right" aria-hidden="true"></i><a href="'.e(url('/admin/sortition/'.$raffle->id.'/listSortition')).'">'.e($raffle->title).'</a>' : '')
            .'<i class="bi bi-chevron-right" aria-hidden="true"></i><span aria-current="page">'.e($title).'</span></nav>';

        return LegacyView::render('admin/components/page_header', [
            'breadcrumb' => $breadcrumb,
            'title' => e($title),
            'subtitle' => '<p class="adm-hint">'.e(__($raffle ? 'admin.raffle_form.edit_subtitle' : 'admin.raffle_form.create_subtitle')).'</p>',
            'actions' => $raffle ? AdminUi::badge(AdminUi::raffleStatus($raffle->status, $raffle->winnersList() !== [])) : '',
        ]);
    }

    /** @return list<array{key: int, url: string}> */
    private function photoItems(Raffle $raffle): array
    {
        $items = [];
        foreach ($raffle->photosList() as $key => $path) {
            $items[] = ['key' => (int) $key, 'url' => Media::url($path)];
        }

        return $items;
    }

    public function update(Request $request, int $raffleId): RedirectResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle) {
            return redirect('/admin/sortition');
        }

        $data = $this->validateForm($request, $raffle);

        $raffle->fill([
            'draw_date' => $data['date_sortition'] ?? null,
            'title' => $data['title'],
            'description' => $data['description'] ?? '',
            'draw_rules' => $data['draw_rules'] ?? '',
            'photos' => json_encode(array_merge($raffle->photosList(), $this->uploadPhotos($request))),
        ]);

        // Quantidade e preço só mudam antes da rifa ser liberada: a tarifa paga depende dos dois (teto em % do valor total).
        if ($raffle->status === Raffle::STATUS_AWAITING_PAYMENT) {
            $raffle->number_price = $data['price'];

            $newTotal = (int) ($data['generated_numbers'] ?? 0);
            if ($newTotal > 0 && $newTotal !== (int) $raffle->total_numbers) {
                if (! $this->raffleNumbers->reset($raffle)) {
                    return redirect('/admin/sortition/'.$raffle->id.'/edit?status=numbers_locked_payments');
                }
                $raffle->total_numbers = $newTotal;
            }
        }

        $raffle->fill($this->modelSettings($data, $raffle));

        $raffle->save();

        return redirect('/admin/sortition?status=updated');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $raffle = $this->ownedRaffle($request->input('idDeleteSortition'));
        if (! $raffle) {
            return redirect('/admin/sortition');
        }

        if ($raffle->status !== Raffle::STATUS_AWAITING_PAYMENT) {
            return redirect('/admin/sortition?status=no_delete_status_dif');
        }

        if ($this->raffleNumbers->hasLivePayments($raffle)) {
            return redirect('/admin/sortition?status=numbers_locked_payments');
        }

        if ($raffle->takenNumbers()->exists()) {
            return redirect('/admin/sortition?status=exists_numbers_selecteds');
        }

        foreach ($raffle->photosList() as $path) {
            Media::delete($path);
        }

        $raffle->delete();

        return redirect('/admin/sortition?status=deleted');
    }

    public function deleteImage(Request $request, int $raffleId): RedirectResponse|JsonResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle) {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => __('admin.raffles.link.not_found')], 404)
                : redirect('/admin/sortition');
        }

        $photos = $raffle->photosList();
        $key = (int) $request->input('keyPhoto');

        if (isset($photos[$key])) {
            Media::delete($photos[$key]);
            unset($photos[$key]);
            $raffle->photos = json_encode(array_values($photos));
            $raffle->save();
        }

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => __('admin.raffle_form.photos.deleted'),
                'photos' => $this->photoItems($raffle),
            ]);
        }

        return redirect("/admin/sortition/{$raffleId}/edit?status=deleted");
    }

    /** Rota antiga "Números marcados": agora é a aba Compradores da gestão da rifa. */
    public function marked(Request $request, int $raffleId): RedirectResponse
    {
        if (! $this->ownedRaffle($raffleId)) {
            return redirect('/admin/sortition');
        }

        return redirect($this->manageUrl($raffleId, ['tab' => 'buyers', 'status' => (string) $request->query('status', '')]));
    }

    /** Dono confirma o pagamento: reservas dos compradores (customers[] ou idCustomer) viram pagas. */
    public function confirmNumbers(Request $request, int $raffleId, AdminRaffleManage $manage): RedirectResponse|JsonResponse
    {
        return $this->changeReserved($request, $raffleId, $manage, confirm: true);
    }

    /** Dono cancela a reserva: números dos compradores voltam a ficar disponíveis. */
    public function cancelNumbers(Request $request, int $raffleId, AdminRaffleManage $manage): RedirectResponse|JsonResponse
    {
        return $this->changeReserved($request, $raffleId, $manage, confirm: false);
    }

    /** Confirmação/cancelamento em lote. fetch (Accept: application/json) recebe JSON com os dados novos da tela. */
    private function changeReserved(Request $request, int $raffleId, AdminRaffleManage $manage, bool $confirm): RedirectResponse|JsonResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle) {
            return $this->manageNotFound($request);
        }

        $ids = array_values(array_filter(array_map('intval', (array) ($request->input('customers') ?? $request->input('idCustomer')))));
        $numbers = $confirm ? [] : array_values(array_filter(array_map('intval', (array) $request->input('numbers', []))));
        if ($numbers !== [] && count($ids) !== 1) {
            $numbers = [];
            $ids = [];
        }
        ['changed' => $changed, 'locked' => $locked] = $manage->changeReserved($raffle, $ids, $confirm, $numbers);
        $key = $confirm ? 'confirmed' : 'cancelled';
        $lockedMessage = $locked === [] ? null : trans_choice('admin.manage.toast.locked_payment', count($locked), ['numbers' => implode(', ', $locked)]);

        if (! $request->expectsJson()) {
            $status = match (true) {
                $locked !== [] => 'numbers_locked_payment',
                $changed > 0 => 'numbers_'.$key,
                default => 'nothing_changed',
            };

            return redirect($this->manageUrl($raffle->id, ['tab' => 'buyers', 'status' => $status]));
        }

        if ($changed === 0) {
            return response()->json([
                'status' => 'error',
                'message' => $lockedMessage ?? __('admin.manage.toast.nothing_changed'),
                'locked' => $locked,
                'data' => $manage->payload($raffle),
            ], $locked !== [] ? 409 : 422);
        }

        $message = trans_choice('admin.manage.toast.'.$key, $changed, ['count' => AdminUi::integer($changed)]);

        return response()->json([
            'status' => 'success',
            'message' => $lockedMessage === null ? $message : $message.' '.$lockedMessage,
            'changed' => $changed,
            'locked' => $locked,
            'data' => $manage->payload($raffle),
        ]);
    }

    /** Gestão da rifa: abas Compradores (padrão), Bilhetes (grade) e Histórico. Sem jQuery. */
    public function manage(Request $request, int $raffleId, AdminRaffleManage $manage, AdminRafflePayments $payments): RedirectResponse|string
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle) {
            return redirect('/admin/sortition');
        }

        $paymentList = $payments->list($raffle, $request->query('payments') === AdminRafflePayments::FILTER_ATTENTION);

        $this->raffleNumbers->releaseOrphans($raffle);

        $data = $manage->payload($raffle);
        $stats = AdminDashboard::stats($raffle);
        $tab = in_array($request->query('tab'), AdminRaffleManage::TABS, true) ? (string) $request->query('tab') : 'buyers';
        $shareUrl = url('/share/'.$raffle->share_code);
        $pending = count(array_filter($data['buyers'], fn ($buyer) => $buyer['reserved'] !== []));

        $json = json_encode($data + [
            'raffleId' => $raffle->id,
            'title' => $raffle->title,
            'shareUrl' => $shareUrl,
            'reservationMinutes' => $raffle->reservation_minutes,
            'tab' => $tab,
            'filter' => $pending > 0 ? 'pending' : 'all',
            'endpoints' => [
                'confirm' => url('/admin/sortition/'.$raffle->id.'/confirmNumbersCustomers'),
                'cancel' => url('/admin/sortition/'.$raffle->id.'/cancelNumbersCustomers'),
                'assign' => url('/admin/sortition/fastRegisterCustomersNumbers'),
                'lookup' => url('/api/v1/customers/getDataCustomers'),
            ],
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

        $content = LegacyView::render('admin/modules/sortition/manage/index', [
            'header' => $this->manageHeader($raffle, $shareUrl),
            'flash' => $this->suspendedNotice($raffle).$this->status($request),
            'release' => $this->releasePanel($raffle),
            // Antes de publicar os contadores estão todos em zero: o painel de liberação ocupa o lugar deles
            'kpis_hidden' => $this->isPayable($raffle) ? ' hidden' : '',
            'paid' => AdminUi::integer($stats['paid']),
            'paid_amount' => e($raffle->formatMoney($stats['paid_amount'])),
            'reserved' => AdminUi::integer($stats['reserved']),
            'reserved_amount' => e($raffle->formatMoney($stats['reserved_amount'])),
            'free' => AdminUi::integer($stats['free']),
            'total' => AdminUi::integer($stats['total']),
            'percent' => $stats['percent'],
            'buyers' => LegacyView::render('admin/modules/sortition/manage/buyers'),
            'tickets' => LegacyView::render('admin/modules/sortition/manage/tickets'),
            'history' => $this->historyPanel($raffle, $manage),
            'payments_count' => $paymentList['attention'] > 0
                ? '<span class="adm-chip__count adm-chip__count--danger" title="'.e(trans_choice('admin.manage.payments.attention_count', $paymentList['attention'], ['count' => AdminUi::integer($paymentList['attention'])])).'">'
                    .AdminUi::integer($paymentList['attention']).'</span>'
                : '',
            // Nomes de compradores com "{{...}}" não podem virar variáveis da view
            'payments' => str_replace('{{', '{&#123;', $this->paymentsPanel($raffle, $paymentList, $payments, $request->query('payments') === AdminRafflePayments::FILTER_ATTENTION)),
            // Por último: nomes de compradores com "{{...}}" não podem ser trocados por outras variáveis da view.
            'data' => str_replace('{{', '{\u007b', (string) $json),
        ]);

        return $this->panel(__('admin.title.manage'), $content, 'sortition');
    }

    private function manageHeader(Raffle $raffle, string $shareUrl): string
    {
        $breadcrumb = '<nav class="adm-breadcrumb" aria-label="'.e(__('admin.manage.breadcrumb')).'">'
            .'<a href="'.e(url('/admin/sortition')).'">'.e(__('admin.nav.raffles')).'</a>'
            .'<i class="bi bi-chevron-right" aria-hidden="true"></i><span aria-current="page">'.e($raffle->title).'</span></nav>';

        $copy = e(__('admin.raffles.row.copy_link', ['title' => $raffle->title]));

        return LegacyView::render('admin/components/page_header', [
            'breadcrumb' => $breadcrumb,
            'title' => e($raffle->title),
            'subtitle' => '<div class="adm-manage__meta">'
                .AdminUi::badge(AdminUi::raffleBadgeKey($raffle))
                .'<button type="button" class="adm-rl__link" x-data x-copy="$el.dataset.url" data-url="'.e($shareUrl).'" aria-label="'.$copy.'" title="'.$copy.'">'
                .'<i class="bi bi-link-45deg" aria-hidden="true"></i><span class="adm-rl__url">'.e(preg_replace('#^https?://#', '', $shareUrl)).'</span>'
                .'<i class="bi bi-files" aria-hidden="true"></i></button></div>',
            'actions' => ($this->isPayable($raffle)
                ? '<a class="adm-btn adm-btn--primary" href="'.e(url('/admin/'.$raffle->id.'/checkout')).'"><i class="bi bi-credit-card" aria-hidden="true"></i>'
                    .e(__('admin.manage.pay_release', ['amount' => $this->releaseAmountLabel($raffle)])).'</a>'
                : '')
                .'<a class="adm-btn adm-btn--secondary" href="'.e($shareUrl).'" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>'
                .e(__('admin.manage.public_page')).'</a>'
                .'<a class="adm-btn adm-btn--secondary" href="'.e(url('/admin/sortition/'.$raffle->id.'/edit')).'"><i class="bi bi-pencil" aria-hidden="true"></i>'
                .e(__('admin.raffles.menu.edit')).'</a>',
        ]);
    }

    /** Rifa aguardando liberação que o dono pode pagar (suspensa não passa pelo checkout). */
    private function isPayable(Raffle $raffle): bool
    {
        return $raffle->status === Raffle::STATUS_AWAITING_PAYMENT && ! $raffle->isSuspended();
    }

    /** Tarifa de liberação a pagar (já com o desconto do cupom), formatada. */
    private function releaseAmountLabel(Raffle $raffle): string
    {
        return Money::format(ReleaseFee::amount($raffle), PlatformSetting::FEE_CURRENCY);
    }

    /** Gestão da rifa aguardando liberação: o que falta para publicar (criada → pagar → compartilhar) e quanto ela pode arrecadar. */
    private function releasePanel(Raffle $raffle): string
    {
        if (! $this->isPayable($raffle)) {
            return '';
        }

        $amount = $this->releaseAmountLabel($raffle);
        $steps = [
            [
                'state' => 'is-done',
                'marker' => '<i class="bi bi-check-lg"></i>',
                'title' => e(__('admin.manage.release.step_created')),
                'text' => e(__('admin.manage.release.step_created_text')),
                'action' => '<a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.e(url('/admin/sortition/'.$raffle->id.'/edit')).'">'
                    .'<i class="bi bi-pencil" aria-hidden="true"></i>'.e(__('admin.manage.release.step_created_cta')).'</a>',
            ],
            [
                'state' => 'is-next',
                'marker' => '2',
                'title' => e(__('admin.manage.release.step_pay')),
                'text' => e(__('admin.manage.release.step_pay_text', ['amount' => $amount])),
                'action' => '<a class="adm-btn adm-btn--primary adm-btn--sm" href="'.e(url('/admin/'.$raffle->id.'/checkout')).'">'
                    .'<i class="bi bi-credit-card" aria-hidden="true"></i>'.e(__('admin.manage.pay_release', ['amount' => $amount])).'</a>',
            ],
            [
                'state' => '',
                'marker' => '3',
                'title' => e(__('admin.manage.release.step_share')),
                'text' => e(__('admin.manage.release.step_share_text')),
                'action' => '',
            ],
        ];

        return LegacyView::render('admin/modules/sortition/manage/release', [
            'steps' => implode('', array_map(fn (array $step) => LegacyView::render('admin/modules/home/dashboard/onboarding_step', $step), $steps)),
            'numbers' => AdminUi::integer((int) $raffle->total_numbers),
            'price' => e($raffle->formatMoney((float) $raffle->number_price)),
            'potential' => e($raffle->formatMoney((int) $raffle->total_numbers * (float) $raffle->number_price)),
            'fee' => e($amount),
        ]);
    }

    /** Aviso ao dono quando a gestão suspendeu a rifa (com data e motivo). */
    private function suspendedNotice(Raffle $raffle): string
    {
        if (! $raffle->isSuspended()) {
            return '';
        }

        return LegacyView::render('admin/components/notice', [
            'tone' => 'danger',
            'role' => 'alert',
            'icon' => 'bi-pause-circle-fill',
            // Motivo com "{{...}}" não pode virar variável da view
            'message' => str_replace('{{', '{&#123;', e(__('admin.manage.suspended_notice', [
                'date' => $raffle->suspended_at->translatedFormat(__('common.datetime_format')),
                'reason' => (string) $raffle->suspended_reason,
            ]))),
        ]);
    }

    /** Aba Histórico (renderizada no servidor). */
    private function historyPanel(Raffle $raffle, AdminRaffleManage $manage): string
    {
        $items = '';
        foreach ($manage->history($raffle) as $event) {
            $items .= $this->historyItem($raffle, $event);
        }

        if ($items === '') {
            return LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-clock-history',
                'title' => e(__('admin.manage.history.empty_title')),
                'text' => e(__('admin.manage.history.empty_text')),
                'cta' => '',
            ]);
        }

        return LegacyView::render('admin/modules/sortition/manage/history', ['items' => $items]);
    }

    /** @param  array{at: Carbon|null, type: string, name?: string, count?: int, numbers?: list<int>, gateway?: string|null, status?: string|null}  $event */
    private function historyItem(Raffle $raffle, array $event): string
    {
        $numbers = '';
        if (! empty($event['numbers'])) {
            $shown = array_slice($event['numbers'], 0, 12);
            foreach ($shown as $number) {
                $numbers .= '<span class="adm-num-chip">'.e($raffle->label($number)).'</span>';
            }
            $rest = count($event['numbers']) - count($shown);
            if ($rest > 0) {
                $numbers .= '<span class="adm-num-chip adm-num-chip--more">+'.AdminUi::integer($rest).'</span>';
            }
            $numbers = '<div class="adm-num-chips">'.$numbers.'</div>';
        }

        $approved = ($event['status'] ?? null) === 'approved';
        $count = ['name' => $event['name'] ?? '', 'count' => AdminUi::integer($event['count'] ?? 0)];

        [$icon, $tone, $text, $badge] = match ($event['type']) {
            'paid' => ['bi-check-circle-fill', 'paid', trans_choice('admin.manage.history.paid', $event['count'], $count), AdminUi::badge('paid')],
            'reserved' => ['bi-hourglass-split', 'pending', trans_choice('admin.manage.history.reserved', $event['count'], $count), AdminUi::badge('pending')],
            'cancelled', 'expired', 'payment_failed' => ['bi-x-circle', 'cancelled', trans_choice('admin.manage.history.'.$event['type'], $event['count'], $count), ''],
            'release' => ['bi-credit-card', $approved ? 'paid' : 'pending', __('admin.manage.history.release', ['gateway' => $event['gateway'] ?: '—']),
                AdminUi::badge($approved ? 'paid' : 'pending', $approved ? null : (string) ($event['status'] ?: __('admin.status.pending')))],
            default => ['bi-flag', 'neutral', __('admin.manage.history.created'), ''],
        };

        return LegacyView::render('admin/modules/sortition/manage/history_item', [
            'icon' => $icon,
            'tone' => $tone,
            'text' => e($text),
            'badge' => $badge,
            'numbers' => $numbers,
            'datetime' => e($event['at']?->toIso8601String() ?? ''),
            'date' => e($event['at'] ? $event['at']->translatedFormat(__('common.datetime_format')) : __('admin.manage.history.no_date')),
        ]);
    }

    /**
     * Aba Pagamentos (renderizada no servidor): filtro "Com ocorrência" via ?payments=issues.
     *
     * @param  array{items: list<array{payment: NumberPayment, other_account: bool, attention: bool, checkable: bool, resolvable: bool, issue: string|null}>, total: int, attention: int}  $list
     */
    private function paymentsPanel(Raffle $raffle, array $list, AdminRafflePayments $payments, bool $onlyAttention): string
    {
        $chips = '';
        foreach (['all' => $list['total'], AdminRafflePayments::FILTER_ATTENTION => $list['attention']] as $key => $count) {
            $active = ($key === AdminRafflePayments::FILTER_ATTENTION) === $onlyAttention;
            $href = $this->manageUrl($raffle->id, ['tab' => 'payments', 'payments' => $key === 'all' ? '' : $key]);

            $chips .= '<a class="adm-chip'.($active ? ' is-active' : '').'" href="'.e(url($href)).'"'.($active ? ' aria-current="true"' : '').'>'
                .($key === 'all' ? '' : '<i class="bi bi-exclamation-triangle" aria-hidden="true"></i>')
                .e(__('admin.manage.payments.chip_'.$key))
                .'<span class="adm-chip__count">'.AdminUi::integer($count).'</span></a>';
        }

        $rows = '';
        foreach ($list['items'] as $item) {
            $rows .= $this->paymentRow($raffle, $item, $payments);
        }

        $body = match (true) {
            $rows !== '' => LegacyView::render('admin/modules/sortition/manage/payments_table', ['rows' => $rows]),
            $onlyAttention => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-check-circle',
                'title' => e(__('admin.manage.payments.no_attention_title')),
                'text' => e(__('admin.manage.payments.no_attention_text')),
                'cta' => '',
            ]),
            default => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-credit-card',
                'title' => e(__('admin.manage.payments.empty_title')),
                'text' => e(__('admin.manage.payments.empty_text')),
                'cta' => '',
            ]),
        };

        return LegacyView::render('admin/modules/sortition/manage/payments', ['chips' => $chips, 'body' => $body]);
    }

    /** @param  array{payment: NumberPayment, other_account: bool, attention: bool, checkable: bool, resolvable: bool, issue: string|null}  $item */
    private function paymentRow(Raffle $raffle, array $item, AdminRafflePayments $payments): string
    {
        $payment = $item['payment'];
        $buyer = $payments->buyerName($payment);

        $numbers = '';
        $shown = array_slice($payment->numbers, 0, 12);
        foreach ($shown as $number) {
            $numbers .= '<span class="adm-num-chip">'.e($raffle->label((int) $number)).'</span>';
        }
        $rest = count($payment->numbers) - count($shown);
        if ($rest > 0) {
            $numbers .= '<span class="adm-num-chip adm-num-chip--more">+'.AdminUi::integer($rest).'</span>';
        }

        $action = $item['checkable']
            ? '<form method="post" action="'.e(url('/admin/sortition/'.$raffle->id.'/payments/'.$payment->id.'/check')).'">'.csrf_field()
                .'<button type="submit" class="adm-btn adm-btn--secondary adm-btn--sm" title="'.e(__('admin.manage.payments.check_hint')).'">'
                .'<i class="bi bi-arrow-repeat" aria-hidden="true"></i>'.e(__('admin.manage.payments.check')).'</button></form>'
            : '';

        if ($item['resolvable']) {
            $action .= '<form method="post" class="adm-pay__resolve" action="'.e(url('/admin/sortition/'.$raffle->id.'/payments/'.$payment->id.'/resolve')).'"'
                .' x-data @submit.prevent="if (await $store.confirm.ask({ title: $t(\'payment_resolve_title\'), message: $t(\'payment_resolve_text\', { buyer: $el.dataset.buyer }), confirmLabel: $t(\'payment_resolve_ok\') })) { $el.submit() }"'
                .' data-buyer="'.e($buyer).'">'.csrf_field()
                .'<button type="submit" class="adm-btn adm-btn--secondary adm-btn--sm" title="'.e(__('admin.manage.payments.resolve_hint')).'">'
                .'<i class="bi bi-check2-circle" aria-hidden="true"></i>'.e(__('admin.manage.payments.resolve')).'</button></form>';
        }

        $notices = [];
        if ($item['other_account']) {
            $notices[] = ['pending', 'bi-shuffle', __('admin.manage.payments.other_account', [
                'account' => (string) $payment->gateway_collector_id,
                'gateway' => app(PaymentGateways::class)->labelFor((string) ($payment->gateway ?: NumberPayment::DEFAULT_GATEWAY), $this->customer()),
                'buyer' => $buyer,
            ])];
        }
        if ($item['issue'] !== null) {
            $resolvedAt = $payment->hasOpenIssue() ? null : $payment->issue_resolved_at;
            $notices[] = $resolvedAt === null
                ? ['danger', 'bi-exclamation-triangle-fill', $item['issue']]
                : ['paid', 'bi-check-circle-fill', __('admin.manage.payments.issue_resolved', [
                    'issue' => $item['issue'],
                    'date' => $resolvedAt->translatedFormat(__('common.date_format')),
                ])];
        }
        if ($payment->released_at !== null) {
            $notices[] = ['pending', 'bi-unlock', __('admin.manage.payments.released', [
                'date' => $payment->released_at->translatedFormat(__('common.datetime_format')),
            ])];
        }

        $notice = '';
        foreach ($notices as [$tone, $icon, $text]) {
            $notice .= LegacyView::render('admin/components/notice', ['tone' => $tone, 'role' => 'note', 'icon' => $icon, 'message' => e($text)]);
        }

        $statusKey = AdminUi::paymentStatus((string) $payment->status);
        $date = $payment->paid_at ?? $payment->created_at;

        return LegacyView::render('admin/modules/sortition/manage/payment_row', [
            'id' => $payment->id,
            'row_class' => $item['attention'] ? ' is-attention' : '',
            'datetime' => e($date?->toIso8601String() ?? ''),
            'date' => e($date ? $date->translatedFormat(__('common.datetime_format')) : '—'),
            'buyer' => e($buyer),
            'numbers' => '<div class="adm-num-chips">'.$numbers.'</div>',
            'amount' => e($raffle->formatMoney((float) $payment->amount)),
            'method' => e(__('admin.manage.payments.methods.'.($payment->method === NumberPayment::METHOD_CHECKOUT_PRO ? 'checkout_pro' : 'pix'))),
            'badge' => AdminUi::badge($statusKey, $item['other_account'] ? __('admin.manage.payments.status_other_account') : null),
            'action' => $action,
            'notice' => $notice === '' ? '' : '<tr class="adm-pay__issue"><td colspan="7">'.$notice.'</td></tr>',
        ]);
    }

    /**
     * "Conferir agora": consulta o pagamento na API do Mercado Pago do dono e aplica o resultado (dono da rifa apenas).
     * Pendentes de outra conta não são consultados (o token conectado não enxerga esse pagamento).
     */
    public function checkPayment(int $raffleId, int $paymentId, NumberPaymentSync $sync, AdminRafflePayments $payments): RedirectResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        $payment = $raffle ? NumberPayment::query()->where('raffle_id', $raffle->id)->find($paymentId) : null;
        abort_if(! $payment, 404);

        $status = match (true) {
            $payment->isFromOtherAccount($payments->ownerAccounts($raffle)) => 'payment_other_account',
            ! in_array($payment->status, AdminRafflePayments::CHECKABLE_STATUSES, true) => 'payment_not_checkable',
            default => null,
        };

        if ($status === null) {
            $wasStatus = $payment->status;
            $payment = $sync->sync($payment);
            $status = match (true) {
                $payment->isApproved() => 'payment_checked_approved',
                $payment->status !== $wasStatus => 'payment_checked_updated',
                default => 'payment_checked_unchanged',
            };
        }

        return redirect($this->manageUrl($raffle->id, ['tab' => 'payments', 'status' => $status]));
    }

    /**
     * "Marcar como resolvida": a ocorrência deixa de contar nos avisos (lista de rifas, dashboard, filtro "Com ocorrência"),
     * mas continua no histórico. Só o dono da rifa; uma ocorrência nova no mesmo pagamento reabre.
     */
    public function resolvePaymentIssue(int $raffleId, int $paymentId): RedirectResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        $payment = $raffle ? NumberPayment::query()->where('raffle_id', $raffle->id)->find($paymentId) : null;
        abort_if(! $payment, 404);

        $status = 'payment_issue_not_open';
        DB::transaction(function () use ($payment, &$status) {
            $locked = NumberPayment::query()->lockForUpdate()->find($payment->id);
            if ($locked?->hasOpenIssue()) {
                $locked->resolveIssue($this->customer()->id);
                $locked->save();
                $status = 'payment_issue_resolved';
            }
        });

        return redirect($this->manageUrl($raffle->id, ['tab' => 'payments', 'status' => $status]));
    }

    /** @param  array<string, string>  $query  (tab=buyers é o padrão e sai da URL) */
    private function manageUrl(int $raffleId, array $query = []): string
    {
        $query = array_filter($query, fn ($value, $key) => $value !== '' && ! ($key === 'tab' && $value === 'buyers'), ARRAY_FILTER_USE_BOTH);

        return '/admin/sortition/'.$raffleId.'/listSortition'.($query ? '?'.http_build_query($query) : '');
    }

    private function manageNotFound(Request $request): RedirectResponse|JsonResponse
    {
        return $request->expectsJson()
            ? response()->json(['status' => 'error', 'message' => __('admin.raffles.link.not_found')], 404)
            : redirect('/admin/sortition');
    }

    /** Dono reserva números livres para um comprador (busca por e-mail ou telefone; cria se não existir). */
    public function assignNumbers(Request $request, AdminRaffleManage $manage): RedirectResponse|JsonResponse
    {
        $raffle = $this->ownedRaffle($request->input('codeIDSortition'));
        if (! $raffle) {
            return $this->manageNotFound($request);
        }

        $json = $request->expectsJson();
        $input = $request->input('numbers');
        $selected = array_values(array_unique(array_filter(array_map('intval', is_array($input) ? $input : explode(',', (string) $input)))));
        $email = trim((string) $request->input('email'));
        $phone = Customer::onlyDigitsPhone($request->input('phone'));

        if ($raffle->isSuspended()) {
            return $json
                ? response()->json(['status' => 'error', 'message' => __('admin.manage.suspended_blocked')], 423)
                : redirect($this->manageUrl($raffle->id, ['tab' => 'tickets']));
        }

        $error = match (true) {
            $selected === [] => 'no_numbers',
            $email === '' && $phone === '' => 'contact_required',
            default => null,
        };
        if ($error) {
            return $json
                ? response()->json(['status' => 'error', 'message' => __('admin.manage.assign.'.$error)], 422)
                : redirect($this->manageUrl($raffle->id, ['tab' => 'tickets']));
        }

        $customer = $email !== ''
            ? Customer::query()->where('email', $email)->first()
            : Customer::query()->where('phone', $phone)->first();

        $customer ??= Customer::query()->create([
            'email' => $email ?: null,
            'name' => trim((string) $request->input('username')) ?: __('admin.manage.unnamed'),
            'phone' => $phone,
        ]);

        $result = $manage->assign($raffle, $customer, $selected);

        if (! $json) {
            return redirect($this->manageUrl($raffle->id, ['tab' => 'tickets', 'status' => $result['assigned'] ? 'numbers_assigned' : 'numbers_unavailable']));
        }

        if ($result['assigned'] === []) {
            return response()->json(['status' => 'error', 'message' => __('admin.manage.assign.unavailable'), 'data' => $manage->payload($raffle)], 409);
        }

        $count = count($result['assigned']);
        $message = trans_choice('admin.manage.toast.assigned', $count, ['count' => AdminUi::integer($count), 'name' => $customer->name]);
        if ($result['skipped'] !== []) {
            $message .= ' '.trans_choice('admin.manage.toast.skipped', count($result['skipped']), ['count' => AdminUi::integer(count($result['skipped']))]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $message,
            'assigned' => $result['assigned'],
            'skipped' => $result['skipped'],
            'buyer_id' => $customer->id,
            'data' => $manage->payload($raffle),
        ]);
    }

    /**
     * Pré-visualização da página pública. Rifa liberada ou encerrada: a própria /share/{code} é a prévia fiel.
     * Aguardando liberação: a página pública mostra o pagamento, então o painel explica e oferece os próximos passos.
     */
    public function preview(Request $request, string $shareCode): RedirectResponse|string
    {
        $raffle = Raffle::query()->where('share_code', $shareCode)->where('customer_id', $this->customer()->id)->firstOrFail();

        if ($raffle->status !== Raffle::STATUS_AWAITING_PAYMENT) {
            return redirect('/share/'.$raffle->share_code);
        }

        $content = LegacyView::render('admin/modules/sortition/marked/view', [
            'header' => $this->raffleHeader($raffle, __('admin.preview.title')),
            'empty' => LegacyView::render('admin/components/empty_state', [
                'icon' => 'bi-eye-slash',
                'title' => e(__('admin.preview.awaiting_title')),
                'text' => e(__('admin.preview.awaiting_text')),
                'cta' => '<div class="adm-empty__actions">'
                    .'<a class="adm-btn adm-btn--primary" href="'.e(url('/admin/'.$raffle->id.'/checkout')).'"><i class="bi bi-qr-code" aria-hidden="true"></i>'.e(__('admin.preview.pay')).'</a>'
                    .'<a class="adm-btn adm-btn--secondary" href="'.e(url('/admin/sortition/'.$raffle->id.'/edit')).'"><i class="bi bi-pencil" aria-hidden="true"></i>'.e(__('admin.raffles.menu.edit')).'</a>'
                    .'</div>',
            ]),
        ]);

        return $this->panel(__('admin.preview.title'), $content, 'sortition');
    }

    /** Cabeçalho das telas de uma rifa: breadcrumb Minhas Rifas › rifa › tela, título e badge de status. */
    private function raffleHeader(Raffle $raffle, string $title, string $actions = ''): string
    {
        $breadcrumb = '<nav class="adm-breadcrumb" aria-label="'.e(__('admin.manage.breadcrumb')).'">'
            .'<a href="'.e(url('/admin/sortition')).'">'.e(__('admin.nav.raffles')).'</a>'
            .'<i class="bi bi-chevron-right" aria-hidden="true"></i>'
            .'<a href="'.e($this->manageUrl($raffle->id)).'">'.e($raffle->title).'</a>'
            .'<i class="bi bi-chevron-right" aria-hidden="true"></i><span aria-current="page">'.e($title).'</span></nav>';

        return LegacyView::render('admin/components/page_header', [
            'breadcrumb' => $breadcrumb,
            'title' => e($title),
            'subtitle' => '<div class="adm-manage__meta">'.AdminUi::badge(AdminUi::raffleStatus($raffle->status, $raffle->winnersList() !== []))
                .'<span class="adm-hint">'.e($raffle->title).'</span></div>',
            'actions' => $actions,
        ]);
    }

    /**
     * Ganhadores e encerramento: um formulário só (número + prêmio, com o comprador aparecendo ao digitar), atalho recolhido
     * para os números da Loteria Federal que cabem na rifa e a lista em ordem de prêmio (1º no topo).
     */
    public function winners(Request $request, int $raffleId, LoteriaFederal $loteria): RedirectResponse|string
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle) {
            return redirect('/admin/sortition');
        }

        $winners = $raffle->winnersList();
        $celebrate = $request->query('status') === 'created_winner';
        $lottery = $loteria->summary();

        $items = '';
        foreach ($winners as $key => $winner) {
            $items .= $this->winnerItem($raffle, $winner, $key, $celebrate && $key === array_key_last($winners));
        }

        $prizes = '';
        foreach ($lottery['prizes'] as $prize) {
            $suggestion = LoteriaFederal::suggestedNumber($prize['ticket'], (int) $raffle->total_numbers);
            if ($suggestion === null) {
                continue;
            }
            $prizes .= LegacyView::render('admin/modules/sortition/finish/prize', [
                'number' => $suggestion,
                'position' => e(__('admin.winners.lottery.position', ['position' => $prize['position']])),
                'ticket' => e($prize['ticket']),
                'use' => e(__('admin.winners.lottery.use', ['number' => $raffle->label($suggestion)])),
            ]);
        }
        $prizesBlock = match (true) {
            $prizes !== '' => '<ul class="adm-prizes">'.$prizes.'</ul>',
            $lottery['prizes'] !== [] => '<p class="adm-muted-note">'.e(__('admin.winners.lottery.none_in_range', ['total' => $raffle->label((int) $raffle->total_numbers)])).'</p>',
            default => '<p class="adm-muted-note">'.e(__('admin.dashboard.lottery.unavailable')).'</p>',
        };

        $pending = $raffle->numberCounts()['reserved'];

        $content = LegacyView::render('admin/modules/sortition/finish/winnerLottery', [
            'header' => $this->raffleHeader($raffle, __('admin.winners.title'),
                '<a class="adm-btn adm-btn--secondary" href="'.e($this->manageUrl($raffle->id)).'"><i class="bi bi-sliders" aria-hidden="true"></i>'
                .e(__('admin.raffles.row.manage')).'</a>'),
            'flash' => $this->status($request),
            'data' => json_encode([
                'previewUrl' => url('/admin/sortition/'.$raffle->id.'/winnerPreview'),
                'total' => (int) $raffle->total_numbers,
                'celebrate' => $celebrate,
                'pending' => $pending,
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'add_url' => e(url('/admin/sortition/'.$raffle->id.'/winnerLottery')),
            'total' => (int) $raffle->total_numbers,
            'number_hint' => e(__('admin.winners.number.hint', ['total' => $raffle->label((int) $raffle->total_numbers)])),
            'lottery_contest' => e($lottery['contest']),
            'lottery_date' => e($lottery['date']),
            'prizes' => $prizesBlock,
            'next_position' => e(__('admin.winners.position', ['position' => count($winners) + 1])),
            'count' => AdminUi::integer(count($winners)),
            'winner_list' => $items !== ''
                ? '<ul class="adm-winners__list">'.$items.'</ul>'
                : LegacyView::render('admin/components/empty_state', [
                    'icon' => 'bi-trophy',
                    'title' => e(__('admin.winners.empty.title')),
                    'text' => e(__('admin.winners.empty.text')),
                    'cta' => '',
                ]),
            'finish' => $this->finishBlock($raffle, $winners !== []),
        ]);

        return $this->panel(__('admin.winners.title'), $content, 'sortition');
    }

    /** Card de um ganhador (número, nome, contato, remover). */
    private function winnerItem(Raffle $raffle, object $winner, int $key, bool $new): string
    {
        $phone = Customer::onlyDigitsPhone((string) ($winner->phone ?? ''));
        $email = (string) ($winner->email ?? '');
        $hasBuyer = $phone !== '' || $email !== '';
        $label = $raffle->label((int) $winner->number);

        $meta = array_filter([
            $phone !== '' ? '<span><i class="bi bi-telephone" aria-hidden="true"></i>'.e(Customer::formatPhone($phone)).'</span>' : '',
            $email !== '' ? '<span><i class="bi bi-envelope" aria-hidden="true"></i>'.e($email).'</span>' : '',
        ]);

        return LegacyView::render('admin/modules/sortition/finish/list', [
            'new' => $new ? 'is-new' : '',
            'label' => e($label),
            'badge' => $hasBuyer ? AdminUi::badge('winner') : AdminUi::badge('available', __('admin.winners.no_buyer')),
            'name' => $hasBuyer ? e((string) $winner->name) : e(__('admin.winners.no_buyer_text')),
            'prize' => '<p class="adm-winner__prize"><i class="bi bi-gift" aria-hidden="true"></i>'
                .e(__('admin.winners.position', ['position' => $key + 1]))
                .(($prize = (string) ($winner->prize ?? '')) !== '' ? ' · '.str_replace('{{', '{&#123;', e($prize)) : '').'</p>',
            'meta' => $meta ? '<p class="adm-winner__meta">'.implode('', $meta).'</p>' : '',
            'whatsapp' => $phone !== ''
                ? '<a class="adm-btn adm-btn--whatsapp adm-btn--sm" href="'.e('https://wa.me/55'.$phone).'" target="_blank" rel="noopener">'
                    .'<i class="bi bi-whatsapp" aria-hidden="true"></i>'.e(__('admin.winners.notify')).'</a>'
                : '',
            'delete_url' => e(url('/admin/sortition/'.$raffle->id.'/deleteWinnerLottery/'.$key)),
            'delete_label' => e(__('admin.winners.remove', ['number' => $label])),
        ]);
    }

    /** Rodapé da lista: encerrar a rifa (com confirmação) ou aviso de rifa encerrada. */
    private function finishBlock(Raffle $raffle, bool $hasWinners): string
    {
        if ($raffle->status === Raffle::STATUS_FINISHED) {
            return '<div class="adm-winners__finish adm-winners__finish--done"><i class="bi bi-flag-fill" aria-hidden="true"></i>'
                .'<p>'.e(__('admin.winners.finish.done')).'</p>'
                .'<a class="adm-btn adm-btn--secondary adm-btn--sm" href="'.e(url('/share/'.$raffle->share_code)).'" target="_blank" rel="noopener">'
                .'<i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>'.e(__('admin.manage.public_page')).'</a></div>';
        }

        return '<form class="adm-winners__finish" method="post" action="'.e(url('/admin/sortition/'.$raffle->id.'/executeFinishLottery')).'" @submit.prevent="confirmFinish($el)">'.csrf_field()
            .'<div><p class="adm-winners__finish-title">'.e(__('admin.winners.finish.title')).'</p>'
            .'<p class="adm-hint" id="adm-finish-hint">'.e(__($hasWinners ? 'admin.winners.finish.hint' : 'admin.winners.finish.need_winner')).'</p></div>'
            .'<button type="submit" class="adm-btn adm-btn--primary" aria-describedby="adm-finish-hint"'.($hasWinners ? '' : ' disabled').'>'
            .'<i class="bi bi-flag" aria-hidden="true"></i>'.e(__('admin.winners.finish.button')).'</button></form>';
    }

    /** Prévia do ganhador (JSON): quem comprou o número informado, sem gravar nada. */
    public function previewWinner(Request $request, int $raffleId): JsonResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle) {
            return response()->json(['state' => 'not_found', 'message' => __('admin.winners.preview.not_found')], 404);
        }

        $number = (int) $request->query('number');
        if ($number < 1) {
            return response()->json(['state' => 'invalid', 'message' => __('admin.winners.preview.invalid')], 422);
        }
        if ($number > $raffle->total_numbers) {
            return response()->json(['state' => 'exceeded', 'message' => __('admin.raffles.flash.number_exceeded')], 422);
        }

        $base = ['number' => $number, 'label' => $raffle->label($number)];

        if (collect($raffle->winnersList())->contains(fn ($w) => (int) $w->number === $number)) {
            return response()->json([...$base, 'state' => 'duplicate', 'message' => __('admin.raffles.flash.duplicate_register_winner')], 422);
        }

        $buyer = $this->buyerOf($raffle, $number);
        if (! $buyer) {
            return response()->json([...$base, 'state' => 'none', 'message' => __('admin.winners.preview.none')]);
        }

        [$customer, $situation] = $buyer;
        $status = AdminUi::numberStatus($situation);

        return response()->json([
            ...$base,
            'state' => 'buyer',
            'name' => $customer->name,
            'phone' => Customer::formatPhone(Customer::onlyDigitsPhone((string) $customer->phone)),
            'status' => $status,
            'status_label' => AdminUi::badgeData($status)['label'],
            'message' => $situation === Raffle::RESERVED ? __('admin.winners.preview.reserved') : '',
        ]);
    }

    /**
     * Comprador do número (reservado ou pago) ou null.
     *
     * @return array{0: Customer, 1: string}|null
     */
    private function buyerOf(Raffle $raffle, int $number): ?array
    {
        $drawn = $raffle->takenNumbers()->where('number', $number)->first();
        if (! $drawn || empty($drawn->customer_id)) {
            return null;
        }

        $customer = Customer::query()->find($drawn->customer_id);

        return $customer ? [$customer, $drawn->situation] : null;
    }

    public function addWinner(Request $request, int $raffleId): RedirectResponse
    {
        $back = '/admin/sortition/'.$raffleId.'/winnerLottery';
        $raffle = $this->ownedRaffle($raffleId);
        $numberPost = (int) $request->input('number');

        if (! $raffle) {
            return redirect('/admin/sortition');
        }
        if ($numberPost < 1) {
            return redirect($back);
        }
        if ($numberPost > $raffle->total_numbers) {
            return redirect($back.'?status=number_exceeded');
        }

        $winners = $raffle->winnersList();
        if (collect($winners)->contains(fn ($w) => (int) $w->number === $numberPost)) {
            return redirect($back.'?status=duplicate_register_winner');
        }

        $customer = $this->buyerOf($raffle, $numberPost)[0] ?? null;
        $prize = Str::limit(trim((string) $request->input('prize', '')), 120, '');

        $entry = $customer
            ? ['number' => $numberPost, 'name' => $customer->name, 'email' => $customer->email, 'phone' => $customer->phone, 'prize' => $prize]
            : ['number' => $numberPost, 'name' => 'Não Possui Ganhador', 'email' => '', 'phone' => '', 'prize' => $prize];

        $raffle->winners = json_encode([...$winners, $entry]);
        $raffle->save();

        return redirect($back.'?status=created_winner');
    }

    public function deleteWinner(int $raffleId, int $index): RedirectResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle) {
            return redirect('/admin/sortition');
        }

        $winners = $raffle->winnersList();
        unset($winners[$index]);
        $raffle->winners = json_encode(array_values($winners));
        $raffle->save();

        return redirect('/admin/sortition/'.$raffleId.'/winnerLottery?status=deleted_winner');
    }

    /** Encerra a rifa (exige ao menos um ganhador) e libera números presos sem comprador. */
    public function finish(int $raffleId): RedirectResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle) {
            return redirect('/admin/sortition');
        }

        if (! $raffle->winnersList()) {
            return redirect('/admin/sortition/'.$raffleId.'/winnerLottery?status=winner_not_exists');
        }

        $this->raffleNumbers->releaseOrphans($raffle);
        $raffle->update(['status' => Raffle::STATUS_FINISHED]);

        return redirect('/admin/sortition?status=update_finish_sortition');
    }

    /**
     * Valida o formulário de rifa. Campos do modelo/configurações avançadas ausentes mantêm o valor atual
     * (ou o default na criação); checkbox enviado como "on"/"1"/"0" vira booleano antes de validar.
     */
    private function validateForm(Request $request, ?Raffle $raffle): array
    {
        $editing = $raffle !== null;
        // Preço mascarado no formato do idioma ("R$ 1.234,56" / "$1,234.56"); inválido segue como veio e falha em numeric.
        $price = Money::parse((string) $request->input('price'));
        $request->merge([
            'price' => $price ?? $request->input('price'),
            'date_sortition' => $request->filled('date_sortition') ? $request->input('date_sortition') : null,
        ]);

        foreach (self::BOOLEAN_SETTINGS as $field) {
            if ($request->has($field)) {
                $value = $request->input($field);
                $request->merge([$field => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $value]);
            }
        }

        // Limites por reserva comparados ao total que a rifa terá depois de salvar (travado após a liberação).
        $total = $editing && $raffle->status !== Raffle::STATUS_AWAITING_PAYMENT
            ? (int) $raffle->total_numbers
            : (int) ($request->input('generated_numbers') ?: $raffle?->total_numbers ?: 0);
        $minPerOrder = filter_var($request->input('min_per_order', $raffle?->min_per_order ?? 1), FILTER_VALIDATE_INT);
        $minPerOrder = $minPerOrder === false ? 1 : max(1, $minPerOrder);
        $upTo = fn (string $rule): array => $total > 0 ? [$rule.':'.$total] : [];

        $message = fn (string $key, array $params = []) => __('admin.raffle_form.errors.'.$key, $params);
        $range = $message('numbers_range', ['max' => AdminUi::integer(self::NUMBERS_MAX)]);

        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:0'],
            'generated_numbers' => [$editing ? 'nullable' : 'required', 'integer', 'min:1', 'max:'.self::NUMBERS_MAX],
            'description' => ['nullable', 'string'],
            'draw_rules' => ['nullable', 'string'],
            'date_sortition' => ['nullable', 'date'],
            'photos' => ['nullable', 'array'],
            'photos.*' => ['image', 'max:'.self::PHOTO_MAX_KB],
            'selection_mode' => ['sometimes', 'required', 'string', Rule::in(Raffle::MODES)],
            'allow_random' => ['sometimes', 'boolean'],
            'require_email' => ['sometimes', 'boolean'],
            'show_progress' => ['sometimes', 'boolean'],
            'show_participants' => ['sometimes', 'boolean'],
            'show_ranking' => ['sometimes', 'boolean'],
            'show_purchase_alerts' => ['sometimes', 'boolean'],
            'show_raised' => ['sometimes', 'boolean'],
            'min_per_order' => ['sometimes', 'required', 'integer', 'min:1', ...$upTo('max')],
            'max_per_order' => ['sometimes', 'nullable', 'integer', 'min:'.$minPerOrder, ...$upTo('max')],
            'reservation_minutes' => ['sometimes', 'nullable', 'integer', Rule::in(array_values(array_filter(Raffle::EXPIRATION_OPTIONS)))],
        ], [
            'title.required' => $message('title_required'),
            'title.max' => $message('title_max', ['max' => 255]),
            'price.required' => $message('price_required'),
            'price.numeric' => $message('price_invalid'),
            'price.min' => $message('price_invalid'),
            'generated_numbers.required' => $message('numbers_required'),
            'generated_numbers.integer' => $range,
            'generated_numbers.min' => $range,
            'generated_numbers.max' => $range,
            'date_sortition.date' => $message('date_invalid'),
            'photos.*.image' => $message('photo_image'),
            'photos.*.max' => $message('photo_size', ['size' => self::PHOTO_MAX_KB / 1024]),
            'selection_mode.*' => $message('mode_invalid'),
            'allow_random.boolean' => $message('option_invalid'),
            'require_email.boolean' => $message('option_invalid'),
            'show_progress.boolean' => $message('option_invalid'),
            'show_participants.boolean' => $message('option_invalid'),
            'show_ranking.boolean' => $message('option_invalid'),
            'show_purchase_alerts.boolean' => $message('option_invalid'),
            'show_raised.boolean' => $message('option_invalid'),
            'min_per_order.required' => $message('min_per_order_invalid'),
            'min_per_order.integer' => $message('min_per_order_invalid'),
            'min_per_order.min' => $message('min_per_order_invalid'),
            'min_per_order.max' => $message('min_per_order_total', ['total' => AdminUi::integer($total)]),
            'max_per_order.integer' => $message('max_per_order_invalid'),
            'max_per_order.min' => $message('max_per_order_min', ['min' => AdminUi::integer($minPerOrder)]),
            'max_per_order.max' => $message('max_per_order_total', ['total' => AdminUi::integer($total)]),
            'reservation_minutes.*' => $message('expiration_invalid'),
        ]);
    }

    /**
     * Colunas do modelo/configurações avançadas a gravar: valor validado quando enviado, senão o atual da rifa
     * (ou o default na criação). Com Mercado Pago no dono, o e-mail do colaborador é sempre obrigatório.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function modelSettings(array $data, ?Raffle $raffle): array
    {
        $current = $raffle ?? new Raffle;
        $settings = [];
        foreach (self::MODEL_SETTINGS as $field) {
            $settings[$field] = array_key_exists($field, $data) ? $data[$field] : $current->getAttribute($field);
        }

        foreach (self::BOOLEAN_SETTINGS as $field) {
            $settings[$field] = (bool) $settings[$field];
        }
        $settings['min_per_order'] = max(1, (int) $settings['min_per_order']);
        $settings['max_per_order'] = $settings['max_per_order'] === null ? null : (int) $settings['max_per_order'];
        $settings['reservation_minutes'] = $settings['reservation_minutes'] === null ? null : (int) $settings['reservation_minutes'];

        if ($this->ownerUsesMercadoPago()) {
            $settings['require_email'] = true;
        }

        return $settings;
    }

    /** O gateway ativo do dono é o Mercado Pago (exige e-mail do colaborador na cobrança). */
    private function ownerUsesMercadoPago(): bool
    {
        return app(PaymentGateways::class)->forOwner($this->customer())?->key() === MercadoPagoGateway::KEY;
    }

    /** @return array<int, string> */
    private function uploadPhotos(Request $request): array
    {
        return collect($request->file('photos', []))
            ->filter()
            ->map(fn ($file) => Media::storeImage($file, 'photos'))
            ->values()
            ->all();
    }

    /** Novo código de compartilhamento (fetch no modal "Personalizar link" da lista). */
    public function updateCodeShare(Request $request): array
    {
        $code = Str::slug((string) $request->input('newCodeShare'));
        $raffle = $this->ownedRaffle($request->input('idSortitionEditLink'));

        if (! $raffle) {
            return ['status' => 'error', 'message' => __('admin.raffles.link.not_found')];
        }
        if ($code === '') {
            return ['status' => 'error', 'message' => __('admin.raffles.link.empty')];
        }
        if (mb_strlen($code) > self::SHARE_CODE_MAX) {
            return ['status' => 'error', 'message' => __('admin.raffles.link.too_long', ['max' => self::SHARE_CODE_MAX])];
        }
        if (Raffle::query()->where('share_code', $code)->where('id', '!=', $raffle->id)->exists()) {
            return ['status' => 'error', 'message' => __('admin.raffles.link.exists')];
        }

        $raffle->update(['share_code' => $code]);

        return ['status' => 'success', 'message' => __('admin.raffles.link.updated'), 'code' => $code, 'url' => url('/share/'.$code)];
    }
}
