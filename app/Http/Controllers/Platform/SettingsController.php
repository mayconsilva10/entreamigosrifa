<?php

namespace App\Http\Controllers\Platform;

use App\Models\PlatformAuditLog;
use App\Models\PlatformSetting;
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
 * Configurações da plataforma (só Owner): tarifa de liberação com simulador ao vivo, link de suporte, validade do Pix
 * e aviso global do /admin e do site. Cada seção salva separada e auditada (settings.updated); o histórico vem da auditoria.
 */
class SettingsController extends PlatformController
{
    /** Exemplo inicial do simulador (antes do Alpine carregar). */
    private const SIMULATOR_NUMBERS = 1000;

    private const SIMULATOR_PRICE = 5.0;

    private const HISTORY_LIMIT = 20;

    public function __construct(private PlatformSettingsActions $actions) {}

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
