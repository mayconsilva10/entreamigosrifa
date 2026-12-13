<?php

namespace App\Http\Controllers\Platform;

use App\Models\PlatformAuditLog;
use App\Models\PlatformGatewayAccount;
use App\Models\PlatformSetting;
use App\Services\Platform\PlatformGatewaySettings;
use App\Services\Platform\PlatformSettingsActions;
use App\Support\AdminUi;
use App\Support\LegacyView;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Configurações da plataforma (só Owner): recebimento da taxa (gateways da plataforma), tarifa de liberação com simulador
 * ao vivo, link de suporte, validade do Pix e aviso global do /admin e do site. Cada seção salva separada e auditada (settings.updated); o histórico vem da auditoria.
 */
class SettingsController extends PlatformController
{
    /** Exemplo inicial do simulador (antes do Alpine carregar). */
    private const SIMULATOR_NUMBERS = 1000;

    private const SIMULATOR_PRICE = 5.0;

    private const HISTORY_LIMIT = 20;

    public function __construct(private PlatformSettingsActions $actions, private PlatformGatewaySettings $gatewaySettings) {}

    public function index(): string
    {
        $current = $this->actions->current();
        $value = fn (string $field) => old($field, $current[$field]);

        $content = LegacyView::render('platform/modules/settings/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('platform.nav.settings')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('platform.settings.subtitle')).'</p>',
                'actions' => '',
            ]),
            'gateways' => $this->gatewaysSection(),
            'fees' => $this->feesSection($value),
            'general' => $this->generalSection($value),
            'notice' => $this->noticeSection($value),
            'history' => Gate::allows('platform.audit.view') ? $this->historySection() : '',
        ]);

        return $this->panel(__('platform.nav.settings'), $content, 'settings');
    }

    public function updateFees(Request $request): RedirectResponse
    {
        return $this->save($request, 'fees');
    }

    public function updateGeneral(Request $request): RedirectResponse
    {
        return $this->save($request, 'general');
    }

    public function updateNotice(Request $request): RedirectResponse
    {
        return $this->save($request, 'notice');
    }

    private function save(Request $request, string $section): RedirectResponse
    {
        $input = PlatformSettingsActions::normalize($section, $request->only(PlatformSettingsActions::SECTIONS[$section]));
        $messages = [];
        foreach (PlatformSettingsActions::SECTIONS[$section] as $field) {
            $messages[$field.'.*'] = __('platform.settings.errors.'.$field, [
                'min' => PlatformSetting::PIX_MIN_MINUTES,
                'max' => match ($field) {
                    'price_per_number' => PlatformSettingsActions::PRICE_MAX,
                    'release_fee_minimum' => PlatformSettingsActions::MINIMUM_MAX,
                    'pix_reservation_minutes' => PlatformSettingsActions::PIX_MAX_MINUTES,
                    'notice_text' => PlatformSettingsActions::NOTICE_MAX,
                    default => 100,
                },
            ]);
        }

        $validator = Validator::make($input, PlatformSettingsActions::rules($section), $messages);
        if ($validator->fails()) {
            return redirect()->route('platform.settings.index')
                ->withInput($request->only(PlatformSettingsActions::SECTIONS[$section]))
                ->withErrors($validator)
                ->with('toast', ['danger', (string) $validator->errors()->first()]);
        }

        $changed = $this->actions->update($section, $validator->validated() + $input);

        return redirect()->route('platform.settings.index')
            ->with('toast', ['success', __($changed ? 'platform.settings.flash.saved' : 'platform.settings.flash.unchanged')]);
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

    /** Número para input type=number (ponto decimal, sem zeros à direita). */
    private static function decimal(mixed $value, int $digits): string
    {
        $number = rtrim(rtrim(number_format((float) str_replace(',', '.', (string) $value), $digits, '.', ''), '0'), '.');

        return $number === '' || $number === '-0' ? '0' : $number;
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

    /**
     * Recebimento da plataforma: situação geral (ativo, reserva do .env ou nenhum), seletor do ativo e um card por
     * gateway do registro (config rifa.platform_gateways), gerado a partir das credenciais que cada um pede.
     */
    private function gatewaysSection(): string
    {
        $cards = $this->gatewaySettings->overview();
        $activeKey = $this->gatewaySettings->activeKey();
        $labels = array_column($cards, 'label', 'key');

        if ($activeKey !== null && ! $this->gatewaySettings->hasActiveAccount()) {
            $status = $this->notice('pending', 'bi-info-circle-fill', __('platform.settings.gateways.status.env_fallback'));
        } elseif ($activeKey !== null) {
            $status = $this->notice('paid', 'bi-check-circle-fill', __('platform.settings.gateways.status.active', ['gateway' => $labels[$activeKey] ?? $activeKey]));
        } else {
            $status = $this->notice('danger', 'bi-exclamation-octagon-fill', __('platform.settings.gateways.status.none'));
        }

        $options = '';
        foreach ($cards as $card) {
            if ($card['connected']) {
                $options .= '<option value="'.e($card['key']).'"'.($card['key'] === $activeKey ? ' selected' : '').'>'.e($card['label']).'</option>';
            }
        }

        $selector = $options === '' ? '' : LegacyView::render('platform/modules/settings/gateway_active', [
            'action' => e(route('platform.settings.gateways.activate')),
            'options' => $options,
            'current' => e((string) $activeKey),
            'confirm_text' => e(__('platform.settings.gateways.active.confirm_text', [
                'previous' => $activeKey !== null ? ($labels[$activeKey] ?? $activeKey) : __('platform.settings.gateways.active.none'),
            ])),
        ]);

        $body = LegacyView::render('platform/modules/settings/gateways', [
            'status' => $status,
            'selector' => $selector,
            'cards' => implode('', array_map(fn (array $card): string => $this->gatewayCard($card), $cards)),
        ]);

        return $this->card('adm-settings-gateways', 'bi-wallet2', __('platform.settings.gateways.title'), $body);
    }

    /**
     * @param  array{key: string, label: string, fields: array<string, bool>, manages_webhook: bool, supports_checkout: bool,
     *     minimum: float, account: PlatformGatewayAccount|null, connected: bool, active: bool, env_fallback: bool}  $card
     */
    private function gatewayCard(array $card): string
    {
        $key = $card['key'];
        $account = $card['account'];
        $connected = $card['connected'];
        $main = (string) array_key_first($card['fields']);

        $badge = match (true) {
            $card['active'] => AdminUi::badge('paid', __('platform.settings.gateways.badges.active')),
            $connected => AdminUi::badge('available', __('platform.settings.gateways.badges.connected')),
            $card['env_fallback'] => AdminUi::badge('pending', __('platform.settings.gateways.badges.env')),
            default => AdminUi::badge('expired', __('platform.settings.gateways.badges.disconnected')),
        };

        $meta = __($card['supports_checkout'] ? 'platform.settings.gateways.facts.pix_card' : 'platform.settings.gateways.facts.pix_only');
        if ($card['minimum'] > 0) {
            $meta .= ' · '.__('platform.settings.gateways.facts.minimum_short', ['amount' => Money::format($card['minimum'], PlatformSetting::FEE_CURRENCY)]);
        }

        if ($connected && $account !== null) {
            $details = [
                __('platform.settings.gateways.facts.account').': '.((string) $account->external_account_id ?: '—'),
                __('platform.settings.gateways.facts.key').' '.__('platform.settings.gateways.facts.key_suffix', ['suffix' => $account->credentialSuffix($main)]),
            ];
            $accountInfo = '<p class="adm-pgw__account-main adm-num">'.e(implode(' · ', $details)).'</p>'
                .'<p class="adm-pgw__account-sub">'.e(__('platform.settings.gateways.facts.connected_at').' '.self::datetime($account->updated_at)
                    .($account->connectedBy !== null ? ' · '.$account->connectedBy->name : '')).'</p>';
        } elseif ($card['env_fallback']) {
            $accountInfo = '<p class="adm-pgw__account-sub">'.e(__('platform.settings.gateways.facts.env_account')).'</p>';
        } else {
            $accountInfo = '<p class="adm-pgw__account-sub">'.e(__('platform.settings.gateways.facts.no_account')).'</p>';
        }

        $fields = '';
        foreach ($card['fields'] as $field => $required) {
            $id = 'adm-pgw-'.$key.'-'.$field;
            $hint = ! $required && $connected && $account?->credential($field) !== ''
                ? __('platform.settings.gateways.keep_blank', ['suffix' => $account->credentialSuffix($field)])
                : self::translated('platform.settings.gateways.hints.'.$key.'.'.$field);

            $fields .= '<div class="adm-field">'
                .'<label class="adm-label" for="'.e($id).'">'.e(self::translated('platform.settings.gateways.fields.'.$field, $field))
                .($required ? '' : ' <span class="adm-hint">('.e(__('platform.settings.gateways.optional')).')</span>').'</label>'
                .'<input class="adm-input adm-num" type="password" name="'.e($field).'" id="'.e($id).'" maxlength="'.PlatformGatewaySettings::CREDENTIAL_MAX.'"'
                .' autocomplete="new-password" spellcheck="false"'.($required ? ' required' : '').($hint !== '' ? ' aria-describedby="'.e($id).'-hint"' : '').'>'
                .($hint !== '' ? '<span class="adm-hint" id="'.e($id).'-hint">'.e($hint).'</span>' : '')
                .'</div>';
        }

        $connectHint = self::translated('platform.settings.gateways.help.'.$key);
        if ($card['active']) {
            $connectHint = trim($connectHint.' '.__('platform.settings.gateways.replace_active'));
        }

        $actions = '';
        if ($account !== null) {
            $actions = LegacyView::render('platform/modules/settings/gateway_actions', [
                'test_action' => e(route('platform.settings.gateways.test', ['gateway' => $key])),
                'disconnect' => $card['active']
                    ? '<span class="adm-hint">'.e(__('platform.settings.gateways.disconnect.active_hint')).'</span>'
                    : LegacyView::render('platform/modules/settings/gateway_disconnect', [
                        'action' => e(route('platform.settings.gateways.disconnect', ['gateway' => $key])),
                    ]),
            ]);
        }

        return LegacyView::render('platform/modules/settings/gateway_card', [
            'key' => e($key),
            'active_class' => $card['active'] ? ' adm-pgw--active' : '',
            'label' => e($card['label']),
            'badge' => $badge,
            'meta' => e($meta),
            'account' => $accountInfo,
            'webhook_status' => $this->gatewayWebhookStatus($card),
            'webhook' => $this->gatewayWebhook($card),
            'fields' => $fields,
            'connect_hint' => $connectHint === '' ? '' : '<p class="adm-hint">'.e($connectHint).'</p>',
            'connect_action' => e(route('platform.settings.gateways.connect', ['gateway' => $key])),
            'connect_label' => e(__($account !== null ? 'platform.settings.gateways.reconnect' : 'platform.settings.gateways.connect_named', ['gateway' => $card['label']])),
            'submit_label' => e(__($account !== null ? 'platform.settings.gateways.reconnect' : 'platform.settings.gateways.connect')),
            'actions' => $actions,
        ]);
    }

    /**
     * Situação do webhook criado pela API ao conectar (só gateways que gerenciam o próprio webhook e já conectados).
     *
     * @param  array{key: string, manages_webhook: bool, account: PlatformGatewayAccount|null, connected: bool}  $card
     */
    private function gatewayWebhookStatus(array $card): string
    {
        if (! $card['manages_webhook'] || ! $card['connected']) {
            return '';
        }

        $https = str_starts_with(route('webhooks.gateway.platform', ['gateway' => $card['key']]), 'https://');
        [$tone, $icon, $message] = $card['account']?->credential('webhook_id') !== ''
            ? ['ok', 'bi-broadcast', __('platform.settings.gateways.webhook.managed_ok')]
            : ['warn', 'bi-exclamation-triangle-fill', __($https ? 'platform.settings.gateways.webhook.managed_failed' : 'platform.settings.gateways.webhook.no_https')];

        return '<p class="adm-pgw__webhook adm-pgw__webhook--'.$tone.'"><i class="bi '.$icon.'" aria-hidden="true"></i>'.e($message).'</p>';
    }

    /**
     * URL do webhook para colar no painel do gateway (gateways que não criam o webhook pela API), dentro do formulário de conexão.
     *
     * @param  array{key: string, manages_webhook: bool}  $card
     */
    private function gatewayWebhook(array $card): string
    {
        if ($card['manages_webhook']) {
            return '';
        }

        $url = route('webhooks.gateway.platform', ['gateway' => $card['key']]);
        $https = str_starts_with($url, 'https://');

        return '<div class="adm-field">'
            .'<span class="adm-label">'.e(__('platform.settings.gateways.webhook.url')).'</span>'
            .'<code class="adm-pgw__url adm-num">'.self::text($url).'</code>'
            .'<span class="adm-hint">'.e(__($https ? 'platform.settings.gateways.webhook.paste' : 'platform.settings.gateways.webhook.no_https')).'</span>'
            .'</div>';
    }

    private function notice(string $tone, string $icon, string $message): string
    {
        return '<div class="adm-notice adm-notice--'.$tone.'" role="note"><i class="bi '.$icon.'" aria-hidden="true"></i>'
            .'<div class="adm-notice__message">'.e($message).'</div></div>';
    }

    /** Tradução opcional: vazio (ou $fallback) quando a chave não existe, para gateways novos não exibirem a chave crua. */
    private static function translated(string $key, string $fallback = ''): string
    {
        $value = __($key);

        return is_string($value) && $value !== $key ? $value : $fallback;
    }

    /** @param  callable(string): mixed  $value */
    private function feesSection(callable $value): string
    {
        $rule = [
            'fee' => (float) self::decimal($value('price_per_number'), 4),
            'feeMinimum' => (float) self::decimal($value('release_fee_minimum'), 2),
            'feeCapPercent' => (float) self::decimal($value('release_fee_cap_percent'), 2),
            'feeCurrency' => PlatformSetting::FEE_CURRENCY,
        ];

        $currencies = '';
        foreach ((array) config('rifa.currencies', [PlatformSetting::FEE_CURRENCY]) as $currency) {
            $currencies .= '<option value="'.e($currency).'"'.($currency === PlatformSetting::FEE_CURRENCY ? ' selected' : '').'>'.e($currency).'</option>';
        }

        $body = LegacyView::render('platform/modules/settings/fees', [
            'action' => e(route('platform.settings.fees')),
            'rule_json' => (string) json_encode($rule, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'price_per_number' => e(self::decimal($value('price_per_number'), 4)),
            'release_fee_minimum' => e(self::decimal($value('release_fee_minimum'), 2)),
            'release_fee_cap_percent' => e(self::decimal($value('release_fee_cap_percent'), 2)),
            'price_max' => PlatformSettingsActions::PRICE_MAX,
            'minimum_max' => PlatformSettingsActions::MINIMUM_MAX,
            'currencies' => $currencies,
            'sim_numbers' => self::SIMULATOR_NUMBERS,
            'sim_price' => self::decimal(self::SIMULATOR_PRICE, 2),
            'sim_result' => e(Money::format(PlatformSetting::releaseFeeFor($rule, self::SIMULATOR_NUMBERS, self::SIMULATOR_PRICE, PlatformSetting::FEE_CURRENCY), PlatformSetting::FEE_CURRENCY)),
            'fee_currency' => e(PlatformSetting::FEE_CURRENCY),
        ]);

        return $this->card('adm-settings-fees', 'bi-calculator', __('platform.settings.fees.title'), $body);
    }

    /** @param  callable(string): mixed  $value */
    private function generalSection(callable $value): string
    {
        $body = LegacyView::render('platform/modules/settings/general', [
            'action' => e(route('platform.settings.general')),
            'support_url' => e((string) $value('support_url')),
            'support_default' => e((string) config('rifa.support_url')),
            'pix_reservation_minutes' => (int) $value('pix_reservation_minutes'),
            'pix_min' => PlatformSetting::PIX_MIN_MINUTES,
            'pix_max' => PlatformSettingsActions::PIX_MAX_MINUTES,
        ]);

        return $this->card('adm-settings-general', 'bi-gear', __('platform.settings.general.title'), $body);
    }

    /** @param  callable(string): mixed  $value */
    private function noticeSection(callable $value): string
    {
        $type = (string) $value('notice_type');
        $types = '';
        foreach (PlatformSetting::NOTICE_TYPES as $option) {
            $types .= '<option value="'.$option.'"'.($type === $option ? ' selected' : '').'>'.e(__('platform.settings.notice.types.'.$option)).'</option>';
        }

        $enabled = filter_var($value('notice_enabled'), FILTER_VALIDATE_BOOLEAN);
        $status = $enabled && PlatformSetting::globalNotice() !== null
            ? AdminUi::badge('paid', __('platform.settings.notice.on'))
            : AdminUi::badge('expired', __('platform.settings.notice.off'));

        $body = LegacyView::render('platform/modules/settings/notice', [
            'action' => e(route('platform.settings.notice')),
            'status' => $status,
            'checked' => $enabled ? ' checked' : '',
            'types' => $types,
            'notice_max' => PlatformSettingsActions::NOTICE_MAX,
            'notice_text' => self::text((string) $value('notice_text')),
        ]);

        return $this->card('adm-settings-notice', 'bi-megaphone', __('platform.settings.notice.title'), $body);
    }

    /** Últimas mudanças (auditoria settings.updated): quem, quando, seção e campos antes → depois. */
    private function historySection(): string
    {
        $logs = PlatformAuditLog::query()
            ->with('admin:id,name')
            ->where('action', 'settings.updated')
            ->latest('id')
            ->limit(self::HISTORY_LIMIT)
            ->get();

        $items = '';
        foreach ($logs as $log) {
            $after = (array) data_get($log->changes, 'after', []);
            $before = (array) data_get($log->changes, 'before', []);
            $section = (string) ($after['section'] ?? '');
            unset($after['section']);

            $changes = '';
            foreach ($after as $field => $new) {
                if (! in_array($field, array_merge(...array_values(PlatformSettingsActions::SECTIONS)), true)) {
                    continue;
                }

                $changes .= '<span class="adm-cell-sub">'.e(__('platform.settings.fields.'.$field)).': '
                    .$this->historyValue($field, $before[$field] ?? null).' → '.$this->historyValue($field, $new).'</span>';
            }

            $sectionKey = 'platform.settings.sections.'.$section;
            $items .= '<li class="adm-timeline__item">'
                .'<span class="adm-timeline__icon" aria-hidden="true"><i class="bi bi-clock-history"></i></span>'
                .'<div class="adm-timeline__body">'
                .'<p class="adm-timeline__text"><strong>'.e(__($sectionKey) === $sectionKey ? __('platform.settings.history.updated') : __($sectionKey)).'</strong> · '
                .self::text($log->admin?->name ?? __('platform.customers.detail.audit.system')).'</p>'
                .$changes
                .'<time class="adm-timeline__date adm-num" datetime="'.e($log->created_at?->toIso8601String() ?? '').'">'.e(self::datetime($log->created_at)).'</time>'
                .'</div></li>';
        }

        return $this->card('adm-settings-history', 'bi-clock-history', __('platform.settings.history.title'), $items === ''
            ? '<p class="adm-muted-note">'.e(__('platform.settings.history.empty')).'</p>'
            : '<ol class="adm-timeline">'.$items.'</ol>');
    }

    /** Valor de um campo no histórico, já escapado. */
    private function historyValue(string $field, mixed $value): string
    {
        return match ($field) {
            'price_per_number' => e(Money::format((float) $value, PlatformSetting::FEE_CURRENCY).($this->hasSubCents((float) $value) ? ' ('.self::decimal($value, 4).')' : '')),
            'release_fee_minimum' => e(Money::format((float) $value, PlatformSetting::FEE_CURRENCY)),
            'release_fee_cap_percent' => e(Money::percent((float) $value)),
            'pix_reservation_minutes' => e(trans_choice('platform.settings.general.minutes', (int) $value, ['count' => (int) $value])),
            'notice_enabled' => e(__($value ? 'platform.settings.notice.on' : 'platform.settings.notice.off')),
            'notice_type' => e(in_array($value, PlatformSetting::NOTICE_TYPES, true) ? __('platform.settings.notice.types.'.$value) : '—'),
            'support_url' => $value === null || $value === '' ? e(__('platform.settings.general.support_default_value')) : '<span class="adm-num">'.self::text((string) $value).'</span>',
            default => $value === null || $value === '' ? '—' : '“'.self::text(Str::limit((string) $value, 80)).'”',
        };
    }

    private function hasSubCents(float $value): bool
    {
        return abs(round($value, 2) - $value) > 0.000001;
    }
}
