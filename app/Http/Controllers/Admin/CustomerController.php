<?php

namespace App\Http\Controllers\Admin;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\Transaction;
use App\Services\AdminPaymentHistory;
use App\Services\Gateways\AcceptsWebhookSecret;
use App\Services\Gateways\GatewayConnection;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\Gateways\PaymentGateway;
use App\Services\Gateways\PaymentGateways;
use App\Services\MercadoPagoOAuth;
use App\Support\AdminUi;
use App\Support\LegacyView;
use App\Support\Media;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Lang;

/**
 * Configurações da conta do dono da rifa (perfil, senha, pagamentos, redes sociais, notificações, histórico de pagamentos).
 * Navegação lateral (desktop) / lista (mobile), cards por seção, sem jQuery.
 */
class CustomerController extends PanelController
{
    /** Seções (ordem do menu): chave => [rota, ícone]. */
    private const SECTIONS = [
        'profile' => ['/admin/customer/profile', 'bi-person-circle'],
        'password' => ['/admin/customer/getPassword', 'bi-shield-lock'],
        'payment' => ['/admin/customer/payment', 'bi-wallet2'],
        'social' => ['/admin/customer/social', 'bi-share'],
        'notification' => ['/admin/customer/notification', 'bi-bell'],
        'history' => ['/admin/customer/payments-history', 'bi-receipt'],
    ];

    /** Tipos de chave Pix aceitos. */
    public const PIX_TYPES = ['random', 'email', 'phone', 'document'];

    /** Redes sociais: chave => [ícone, tipo do input]. */
    private const SOCIAL = [
        'whats_group' => ['bi-whatsapp', 'url'],
        'whats_support' => ['bi-headset', 'url'],
        'facebook' => ['bi-facebook', 'url'],
        'instagram' => ['bi-instagram', 'url'],
        'youtube' => ['bi-youtube', 'url'],
    ];

    private const PHOTO_MAX_KB = 5120;

    private function status(Request $request): string
    {
        $types = [
            'updated' => 'success', 'duplicated' => 'danger', 'password_not_updated' => 'danger', 'password_empty' => 'danger',
            'payments_updated' => 'success', 'social_updated' => 'success', 'profile_updated' => 'success',
            'notification_updated' => 'success', 'password_updated' => 'success',
            'mp_connected' => 'success', 'mp_connect_failed' => 'danger', 'mp_disconnected' => 'success',
            'mp_connected_other_account' => 'danger', 'mp_disconnect_pending' => 'danger', 'mp_token_invalid' => 'danger', 'mp_token_connected' => 'success',
            'gateway_activated' => 'success', 'gateway_activate_failed' => 'danger', 'gateway_connected' => 'success',
            'gateway_key_invalid' => 'danger', 'gateway_disconnected' => 'success', 'gateway_disconnect_pending' => 'danger',
            'gateway_webhook_saved' => 'success', 'gateway_webhook_invalid' => 'danger',
        ];

        $messages = [];
        foreach ($types as $key => $type) {
            $messages[$key] = [$type, e(__('admin.settings.flash.'.$key))];
        }

        // Desconectar com Pix/Checkout ainda pagável: o dono confirma de propósito
        $messages['mp_disconnect_pending'][1] .= ' <button type="submit" form="mp-disconnect-confirm" class="adm-btn adm-btn--ghost adm-btn--sm">'
            .e(__('admin.settings.mp.disconnect_anyway')).'</button>';

        $gateway = (string) $request->query('gateway', '');
        if (app(PaymentGateways::class)->has($gateway)) {
            $messages['gateway_disconnect_pending'][1] .= ' <button type="submit" form="gw-disconnect-confirm-'.e($gateway).'" class="adm-btn adm-btn--ghost adm-btn--sm">'
                .e(__('admin.settings.mp.disconnect_anyway')).'</button>';
        }

        return $this->statusMessage($request, $messages);
    }

    /** Layout comum: cabeçalho, navegação das seções e conteúdo da seção atual. */
    private function settingsPage(Request $request, string $active, string $content): string
    {
        $items = '';
        foreach (self::SECTIONS as $key => [$link, $icon]) {
            $current = $key === $active;
            $items .= '<li><a class="adm-settings__link'.($current ? ' is-active' : '').'" href="'.e(url($link)).'"'.($current ? ' aria-current="page"' : '').'>'
                .'<i class="bi '.$icon.'" aria-hidden="true"></i>'
                .'<span class="adm-settings__text"><span class="adm-settings__label">'.e(__('admin.settings.nav.'.$key)).'</span>'
                .'<span class="adm-settings__desc">'.e(__('admin.settings.nav.'.$key.'_desc')).'</span></span>'
                .'<i class="bi bi-chevron-right adm-settings__chev" aria-hidden="true"></i></a></li>';
        }

        $header = LegacyView::render('admin/components/page_header', [
            'breadcrumb' => '',
            'title' => e(__('admin.settings.title')),
            'subtitle' => '<p class="adm-hint">'.e(__('admin.settings.subtitle')).'</p>',
            'actions' => '',
        ]);

        return LegacyView::render('admin/modules/customers/settings/layout', [
            'header' => $header,
            'items' => $items,
            'current_icon' => self::SECTIONS[$active][1],
            'current_label' => e(__('admin.settings.nav.'.$active)),
            'flash' => $this->status($request),
            'content' => $content,
        ]);
    }

    /** Rota antiga /admin/customers: o perfil agora fica em Configurações. */
    public function index(): RedirectResponse
    {
        return redirect('/admin/customer/profile');
    }

    public function profile(Request $request): string
    {
        $customer = $this->customer();

        $content = LegacyView::render('admin/modules/customers/settings/profile', [
            'name' => e($customer->name),
            'email' => e((string) $customer->email),
            'phone' => e((string) $customer->phone),
            'photo_profile' => e($customer->photoUrl()),
            'max_kb' => self::PHOTO_MAX_KB,
            'max_mb' => self::PHOTO_MAX_KB / 1024,
        ]);

        return $this->panel(__('admin.title.profile'), $this->settingsPage($request, 'profile', $content), 'settings');
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $request->validate(['photo_profile' => ['nullable', 'image', 'max:'.self::PHOTO_MAX_KB]]);

        $customer = $this->customer();
        $customer->name = $request->input('name') ?: $customer->name;
        $customer->phone = Customer::onlyDigitsPhone($request->input('phone', $customer->phone));

        if ($request->hasFile('photo_profile')) {
            if (! filter_var($customer->photo, FILTER_VALIDATE_URL)) {
                Media::delete($customer->photo);
            }
            $customer->photo = Media::storeImage($request->file('photo_profile'), 'profile');
        }

        $customer->save();

        return redirect('/admin/customer/profile?status=profile_updated');
    }

    public function social(Request $request): string
    {
        $social = $this->customer()->settingsArray()['social'];

        $items = '';
        foreach (self::SOCIAL as $network => [$icon, $type]) {
            $value = $social[$network] ?? '';
            $items .= LegacyView::render('admin/modules/customers/settings/toggle_field', [
                'id' => 'social_'.$network,
                'icon' => $icon,
                'type' => $type,
                'label' => e(__('admin.settings.social.'.$network)),
                'hint' => e(__('admin.settings.social.'.$network.'_hint')),
                'placeholder' => e(__('admin.settings.social.'.$network.'_placeholder')),
                'value' => e($value),
                'on' => $value !== '' ? 'true' : 'false',
            ]);
        }

        $content = LegacyView::render('admin/modules/customers/settings/social', ['items' => $items]);

        return $this->panel(__('admin.title.social'), $this->settingsPage($request, 'social', $content), 'settings');
    }

    public function updateSocial(Request $request): RedirectResponse
    {
        $customer = $this->customer();
        $settings = $customer->settingsArray();

        foreach (array_keys($settings['social']) as $network) {
            $settings['social'][$network] = trim((string) $request->input('social_'.$network, ''));
        }

        $customer->saveSettings($settings);

        return redirect('/admin/customer/social?status=social_updated');
    }

    public function notification(Request $request): string
    {
        $chatId = $this->customer()->settingsArray()['notification']['telegram']['chat_id'];

        $content = LegacyView::render('admin/modules/customers/settings/notification', [
            'telegram' => LegacyView::render('admin/modules/customers/settings/toggle_field', [
                'id' => 'telegram_chat_id',
                'icon' => 'bi-telegram',
                'type' => 'text',
                'label' => e(__('admin.settings.notification.telegram')),
                'hint' => e(__('admin.settings.notification.telegram_hint')),
                'placeholder' => e(__('admin.settings.notification.telegram_placeholder')),
                'value' => e($chatId),
                'on' => $chatId !== '' ? 'true' : 'false',
            ]),
        ]);

        return $this->panel(__('admin.title.notifications'), $this->settingsPage($request, 'notification', $content), 'settings');
    }

    public function updateNotification(Request $request): RedirectResponse
    {
        $customer = $this->customer();
        $settings = $customer->settingsArray();
        $settings['notification']['telegram']['chat_id'] = trim((string) $request->input('telegram_chat_id', ''));
        $customer->saveSettings($settings);

        return redirect('/admin/customer/notification?status=notification_updated');
    }

    public function payment(Request $request, MercadoPagoOAuth $oauth, PaymentGateways $gateways): string
    {
        $customer = $this->customer();
        $settings = $customer->settingsArray()['payments'];
        $typeKey = in_array($settings['pix']['type_key'], self::PIX_TYPES, true) ? $settings['pix']['type_key'] : '';

        $pixOptions = '';
        foreach (self::PIX_TYPES as $type) {
            $pixOptions .= '<option value="'.$type.'"'.($type === $typeKey ? ' selected' : '').'>'.e(__('admin.settings.pix.types.'.$type)).'</option>';
        }

        $gatewayList = $this->gatewayCards($customer, $gateways).$this->activeGatewaySelector($customer, $gateways);

        $content = LegacyView::render('admin/modules/customers/settings/payment', [
            'pix' => LegacyView::render('admin/modules/customers/settings/payments/pix', [
                'type_key' => $typeKey,
                'pix_key' => e($settings['pix']['pix_key']),
                'options' => $pixOptions,
            ]),
            'mercado_pago' => $this->mercadoPagoCard($customer, $oauth),
            'gateway_list' => $gatewayList,
        ]);

        return $this->panel(__('admin.title.payments'), $this->settingsPage($request, 'payment', $content), 'settings');
    }

    /** Aviso de token recusado pelo Mercado Pago (renovação negada ou 401): os pagamentos automáticos param até reconectar. */
    private function mercadoPagoTokenWarning(Customer $customer): string
    {
        if (! $customer->hasMercadoPagoTokenError()) {
            return '';
        }

        return LegacyView::render('admin/components/notice', [
            'tone' => 'danger',
            'role' => 'alert',
            'icon' => 'bi-exclamation-triangle-fill',
            'message' => e(__('admin.settings.mp.token_error', ['date' => $customer->mercadoPagoTokenErrorAt()->translatedFormat(__('common.date_format'))])),
        ]);
    }

    /**
     * Card do Mercado Pago. Conectado (OAuth ou Access Token colado): conta, desconectar e "trocar token".
     * Sem conexão: botão do OAuth quando a plataforma tem a aplicação, e o campo do Access Token (aberto quando não há OAuth).
     * O token salvo nunca volta para a tela.
     */
    private function mercadoPagoCard(Customer $customer, MercadoPagoOAuth $oauth): string
    {
        $manualToken = $customer->mercadoPagoManualToken();
        $viaOAuth = $customer->hasMercadoPagoConnected();
        $connected = $viaOAuth || $manualToken !== '';

        $connect = $this->mercadoPagoTokenWarning($customer);
        if ($connected) {
            $account = (string) $customer->mercadoPagoAccountId();
            $text = $viaOAuth
                ? __('admin.settings.mp.connected_text', ['account' => $account])
                : ($account !== '' ? __('admin.settings.mp.token_connected_text', ['account' => $account]) : __('admin.settings.mp.token_connected_plain'));
            $connect .= '<div class="adm-mp-connect is-connected">'
                .'<p><i class="bi bi-shield-check" aria-hidden="true"></i> '.e($text).'</p>'
                .'<button type="submit" form="mp-disconnect" class="adm-btn adm-btn--ghost"><i class="bi bi-x-circle" aria-hidden="true"></i><span>'.e(__('admin.settings.mp.disconnect')).'</span></button>'
                .'</div>';
        } elseif ($oauth->configured()) {
            $connect .= '<div class="adm-mp-connect">'
                .'<p>'.e(__('admin.settings.mp.connect_text')).'</p>'
                .'<a class="adm-btn adm-btn--primary" href="'.e(route('admin.mercadopago.connect')).'"><i class="bi bi-link-45deg" aria-hidden="true"></i><span>'.e(__('admin.settings.mp.connect')).'</span></a>'
                .'</div>';
        }

        $form = LegacyView::render('admin/modules/customers/settings/payments/mercado_pago_token', [
            'submit' => e($connected ? __('admin.settings.mp.token_replace') : __('admin.settings.mp.token_connect')),
        ]);
        $tokenForm = match (true) {
            $viaOAuth => '',
            $connected => '<details class="adm-mp-manual"><summary>'.e(__('admin.settings.mp.token_change')).'</summary>'.$form.'</details>',
            $oauth->configured() => '<details class="adm-mp-manual"><summary>'.e(__('admin.settings.mp.manual')).'</summary>'.$form.'</details>',
            default => $form,
        };

        return LegacyView::render('admin/modules/customers/settings/payments/mercado_pago', [
            'token_state' => $connected
                ? '<span class="adm-badge adm-badge--paid"><i class="bi bi-check-circle-fill" aria-hidden="true"></i>'.e(__('admin.settings.mp.connected')).'</span>'
                : '<span class="adm-badge adm-badge--neutral">'.e(__('admin.settings.mp.token_empty')).'</span>',
            'connect' => $connect,
            'token_form' => $tokenForm,
        ]);
    }

    /** Um card por gateway do registro além do Mercado Pago (que tem o card próprio, com o token manual no formulário). */
    private function gatewayCards(Customer $customer, PaymentGateways $gateways): string
    {
        $cards = '';
        foreach ($gateways->allFor($customer) as $key => $gateway) {
            if ($key !== MercadoPagoGateway::KEY) {
                $cards .= $this->gatewayCard($customer, $gateway);
            }
        }

        return $cards;
    }

    /** Card do gateway pelo tipo de conexão que ele declara: botão do OAuth ou campo da chave de API; estado e desconectar. */
    private function gatewayCard(Customer $customer, PaymentGateway $gateway): string
    {
        $key = $gateway->key();
        $label = $gateway->label();
        $connected = $gateway->isConnected();
        $account = GatewayAccount::of($customer, $key);
        $subtitleKey = 'admin.settings.gateways.subtitles.'.$key;

        $body = '';
        if ($connected) {
            $accountId = (string) $gateway->accountId();
            $text = $accountId !== ''
                ? __('admin.settings.gateways.connected_text', ['gateway' => $label, 'account' => $accountId])
                : __('admin.settings.gateways.connected_text_plain', ['gateway' => $label]);
            $body .= '<div class="adm-mp-connect is-connected">'
                .'<p><i class="bi bi-shield-check" aria-hidden="true"></i> '.e($text).'</p>'
                .'<button type="submit" form="gw-disconnect-'.e($key).'" class="adm-btn adm-btn--ghost"><i class="bi bi-x-circle" aria-hidden="true"></i><span>'.e(__('admin.settings.mp.disconnect')).'</span></button>'
                .'</div>';
        }

        if ($connected && $gateway instanceof AcceptsWebhookSecret) {
            $body .= $this->webhookSecretForm($gateway, $key, $label);
        }

        if ($gateway::connection() === GatewayConnection::ApiKey) {
            $form = LegacyView::render('admin/modules/customers/settings/payments/gateway_api_key', [
                'key' => e($key),
                'hint' => e(__('admin.settings.gateways.api_key_hint', ['gateway' => $label])),
                'submit' => e($connected ? __('admin.settings.gateways.api_key_replace') : __('admin.settings.gateways.connect', ['gateway' => $label])),
            ]);
            $body .= $connected
                ? '<details class="adm-mp-manual"><summary>'.e(__('admin.settings.gateways.api_key_change')).'</summary>'.$form.'</details>'
                : $form;
        } elseif (! $connected) {
            $url = $gateway->connectUrl();
            $body .= $url === null
                ? '<p class="adm-hint">'.e(__('admin.settings.gateways.unavailable', ['gateway' => $label])).'</p>'
                : '<div class="adm-mp-connect"><p>'.e(__('admin.settings.gateways.connect_text', ['gateway' => $label])).'</p>'
                    .'<a class="adm-btn adm-btn--primary" href="'.e($url).'"><i class="bi bi-link-45deg" aria-hidden="true"></i><span>'.e(__('admin.settings.gateways.connect', ['gateway' => $label])).'</span></a></div>';
        }

        $warning = $account?->token_error_at === null ? '' : LegacyView::render('admin/components/notice', [
            'tone' => 'danger',
            'role' => 'alert',
            'icon' => 'bi-exclamation-triangle-fill',
            'message' => e(__('admin.settings.gateways.credential_error', [
                'gateway' => $label,
                'date' => $account->token_error_at->translatedFormat(__('common.date_format')),
            ])),
        ]);

        return LegacyView::render('admin/modules/customers/settings/payments/gateway', [
            'key' => e($key),
            'label' => e($label),
            'subtitle' => e(Lang::has($subtitleKey) ? __($subtitleKey) : __('admin.settings.gateways.subtitle')),
            'state' => $connected
                ? '<span class="adm-badge adm-badge--paid"><i class="bi bi-check-circle-fill" aria-hidden="true"></i>'.e(__('admin.settings.mp.connected')).'</span>'
                : '<span class="adm-badge adm-badge--neutral">'.e(__('admin.settings.mp.token_empty')).'</span>',
            'warning' => $warning,
            'body' => $body,
        ]);
    }

    /**
     * Webhook sem endpoint criado automaticamente (site sem https ou falha da API): URL e eventos a cadastrar no painel
     * do gateway e o campo do segredo que ele gera. Com o endpoint criado, nada aparece.
     */
    private function webhookSecretForm(AcceptsWebhookSecret $gateway, string $key, string $label): string
    {
        $url = $gateway->manualWebhookUrl();

        if ($url === null) {
            return '';
        }

        return LegacyView::render('admin/modules/customers/settings/payments/gateway_webhook_secret', [
            'key' => e($key),
            'url' => e($url),
            'events' => e(implode(', ', $gateway->webhookEvents())),
            'intro' => e(__('admin.settings.gateways.webhook_manual', ['gateway' => $label])),
            'state' => $gateway->hasWebhookSecret()
                ? '<span class="adm-badge adm-badge--paid"><i class="bi bi-check-circle-fill" aria-hidden="true"></i>'.e(__('admin.settings.gateways.webhook_secret_saved')).'</span>'
                : '<span class="adm-badge adm-badge--neutral">'.e(__('admin.settings.mp.token_empty')).'</span>',
        ]);
    }

    /** Seletor do gateway que cobra os novos pagamentos (só aparece com mais de um gateway no registro). */
    private function activeGatewaySelector(Customer $customer, PaymentGateways $gateways): string
    {
        $all = $gateways->allFor($customer);
        if (count($all) < 2) {
            return '';
        }

        $activeKey = $gateways->forOwner($customer)?->key();
        $options = '';
        $anyConnected = false;
        foreach ($all as $key => $gateway) {
            $connected = $gateway->isConnected();
            $anyConnected = $anyConnected || $connected;
            $state = match (true) {
                $key === $activeKey => __('admin.settings.gateways.state_active'),
                $connected => __('admin.settings.gateways.state_connected'),
                default => __('admin.settings.gateways.state_disconnected'),
            };
            $options .= '<label class="adm-gw-option'.($connected ? '' : ' is-disabled').'">'
                .'<input class="adm-check" type="radio" name="gateway" value="'.e($key).'"'.($key === $activeKey ? ' checked' : '').($connected ? '' : ' disabled').'>'
                .'<span class="adm-gw-option__label">'.e($gateway->label()).'</span>'
                .'<span class="adm-hint">'.e($state).'</span>'
                .'</label>';
        }

        return LegacyView::render('admin/modules/customers/settings/payments/gateway_active', [
            'options' => $options,
            'empty' => $anyConnected ? '' : '<p class="adm-hint">'.e(__('admin.settings.gateways.none_connected')).'</p>',
            'disabled' => $anyConnected ? '' : 'disabled',
        ]);
    }

    public function updatePayments(Request $request): RedirectResponse
    {
        $customer = $this->customer();
        $settings = $customer->settingsArray();

        /**
         * O token do Mercado Pago tem formulário próprio (MercadoPagoConnectController::storeToken); aqui só por
         * compatibilidade. O hash do token salvo devolvido pela tela mantém o token; token novo é conferido no gateway.
         */
        $tokenRejected = false;
        $postedToken = trim((string) $request->input('access_token', ''));
        $currentToken = $customer->mercadoPagoManualToken();
        if ($request->has('access_token') && $postedToken !== hash('sha256', $currentToken)) {
            $gateway = new MercadoPagoGateway($customer);
            if ($postedToken === '') {
                $gateway->forgetManualToken();
            } else {
                $tokenRejected = strlen($postedToken) > 500 || ! $gateway->connectWithApiKey($postedToken);
            }
        }

        $type = (string) $request->input('type_key', '');
        $type = in_array($type, self::PIX_TYPES, true) ? $type : '';
        $key = trim((string) $request->input('pix_key', ''));
        // Máscara só existe em CPF/CNPJ e telefone; e-mail e chave aleatória ficam como digitados.
        if (in_array($type, ['document', 'phone'], true)) {
            $key = preg_replace('/\D/', '', $key);
        }
        $settings['payments']['pix']['type_key'] = $type;
        $settings['payments']['pix']['pix_key'] = $key;

        $customer->saveSettings($settings);

        return redirect('/admin/customer/payment?status='.($tokenRejected ? 'mp_token_invalid' : 'payments_updated'));
    }

    public function password(Request $request): string
    {
        $content = LegacyView::render('admin/modules/customers/settings/password');

        return $this->panel(__('admin.title.password'), $this->settingsPage($request, 'password', $content), 'settings');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $new = (string) $request->input('new_pass', '');

        if ($new === '') {
            return redirect('/admin/customer/getPassword?status=password_empty');
        }
        if ($new !== (string) $request->input('confir_new_pass', '')) {
            return redirect('/admin/customer/getPassword?status=password_not_updated');
        }

        $customer = $this->customer();
        $customer->password = Hash::make($new);
        $customer->save();

        return redirect('/admin/customer/getPassword?status=password_updated');
    }

    /** Histórico de pagamentos de liberação das rifas do dono: chips por situação, busca e paginação (?status=&q=&page=). */
    public function paymentsHistory(Request $request, AdminPaymentHistory $history): string
    {
        $result = $history->search($this->customer(), $request->query());
        $base = url('/admin/customer/payments-history');
        $filters = array_filter(['status' => $result['status'], 'q' => $result['q']], fn ($value) => $value !== '');

        $chips = '';
        foreach (['all' => '', ...array_combine(AdminPaymentHistory::STATUSES, AdminPaymentHistory::STATUSES)] as $key => $value) {
            $active = $result['status'] === $value;
            $query = array_filter(array_merge($filters, ['status' => $value]), fn ($v) => $v !== '');
            $chips .= '<a class="adm-chip'.($active ? ' is-active' : '').'" href="'.e($base.($query ? '?'.http_build_query($query) : '')).'"'
                .($active ? ' aria-current="true"' : '').'>'.e(__('admin.history.chips.'.$key))
                .'<span class="adm-chip__count">'.AdminUi::integer($result['counts'][$key]).'</span></a>';
        }

        $rows = '';
        foreach ($result['items'] as $transaction) {
            $rows .= $this->historyRow($transaction);
        }

        $filtered = $filters !== [];
        $body = match (true) {
            $rows !== '' => LegacyView::render('admin/modules/customers/settings/history_table', ['rows' => $rows]),
            default => LegacyView::render('admin/components/empty_state', [
                'icon' => $filtered ? 'bi-search' : 'bi-receipt',
                'title' => e(__($filtered ? 'admin.history.empty.filter_title' : 'admin.history.empty.title')),
                'text' => e(__($filtered ? 'admin.history.empty.filter_text' : 'admin.history.empty.text')),
                'cta' => $filtered
                    ? '<a class="adm-btn adm-btn--secondary" href="'.e($base).'"><i class="bi bi-x-circle" aria-hidden="true"></i>'.e(__('admin.raffles.toolbar.clear')).'</a>'
                    : '',
            ]),
        };

        $content = LegacyView::render('admin/modules/customers/settings/history', [
            'action' => e($base),
            'hidden' => $result['status'] !== '' ? '<input type="hidden" name="status" value="'.e($result['status']).'">' : '',
            'q' => e($result['q']),
            'chips' => $chips,
            'body' => $body,
            'pagination' => $this->pagination($base, $filters, $result['total'], $result['page'], $result['per_page']),
        ]);

        return $this->panel(__('admin.history.title'), $this->settingsPage($request, 'history', $content), 'settings');
    }

    private function historyRow(Transaction $transaction): string
    {
        $raffle = $transaction->raffle;
        $group = AdminPaymentHistory::group($transaction->status);
        $tone = ['approved' => 'paid', 'pending' => 'pending', 'failed' => 'expired'][$group];

        return LegacyView::render('admin/modules/customers/settings/history_row', [
            'date' => e($transaction->created_at?->translatedFormat(__('common.datetime_format')) ?? '—'),
            'datetime' => e($transaction->created_at?->toIso8601String() ?? ''),
            'raffle' => $raffle
                ? '<a href="'.e(url('/admin/sortition/'.$raffle->id.'/listSortition')).'">'.e($raffle->title).'</a>'
                : e(__('admin.history.removed')),
            'gateway' => e($transaction->gatewayLabel()),
            'reference' => e((string) $transaction->gateway_reference),
            'amount' => e(Money::format(AdminPaymentHistory::amount($transaction), 'BRL')),
            'badge' => AdminUi::badge($tone, __('admin.history.status.'.$group)),
        ]);
    }
}
