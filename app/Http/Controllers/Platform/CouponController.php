<?php

namespace App\Http\Controllers\Platform;

use App\Models\Coupon;
use App\Services\Platform\PlatformCoupons;
use App\Support\AdminUi;
use App\Support\LegacyView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Cupons de desconto na tarifa de liberação (Owner e Finance, Gate platform.coupons.manage): lista com usos,
 * criação (percentual ou valor fixo, limite de usos e validade opcionais), desativar e reativar.
 * O dono aplica o código na tela de pagamento da liberação (/admin/{id}/checkout). Toda escrita é auditada em PlatformCoupons.
 */
class CouponController extends PlatformController
{
    private const FIELDS = ['code', 'discount_type', 'discount_value', 'max_uses', 'expires_at', 'note'];

    public function __construct(private PlatformCoupons $coupons) {}

    public function index(): string
    {
        $coupons = $this->coupons->all();

        $rows = '';
        foreach ($coupons as $coupon) {
            $rows .= $this->row($coupon);
        }

        $type = (string) old('discount_type', Coupon::TYPE_PERCENT);

        $content = LegacyView::render('platform/modules/coupons/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('platform.nav.coupons')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('platform.coupons.subtitle')).'</p>',
                'actions' => '',
            ]),
            'count' => '<span class="adm-count">'.AdminUi::integer($coupons->count()).'</span>',
            'rows' => $rows === ''
                ? '<tr><td colspan="6"><p class="adm-muted-note">'.e(__('platform.coupons.empty')).'</p></td></tr>'
                : $rows,
            'create' => LegacyView::render('platform/modules/coupons/create', [
                'action' => e(route('platform.coupons.store')),
                'code' => self::text((string) old('code', '')),
                'type' => $type === Coupon::TYPE_FIXED ? Coupon::TYPE_FIXED : Coupon::TYPE_PERCENT,
                'discount_value' => self::text((string) old('discount_value', '')),
                'max_uses' => self::text((string) old('max_uses', '')),
                'expires_at' => self::text((string) old('expires_at', '')),
                'min_date' => now(config('app.timezone'))->toDateString(),
                'note' => self::text((string) old('note', '')),
                'fixed_max' => PlatformCoupons::FIXED_MAX,
                'max_uses_max' => PlatformCoupons::MAX_USES_MAX,
                'note_max' => PlatformCoupons::NOTE_MAX,
            ]),
        ]);

        return $this->panel(__('platform.nav.coupons'), $content, 'coupons');
    }

    public function store(Request $request): RedirectResponse
    {
        $input = PlatformCoupons::normalize($request->only(self::FIELDS));

        $validator = Validator::make($input, PlatformCoupons::rules($input), [
            'code.required' => __('platform.coupons.errors.code'),
            'code.regex' => __('platform.coupons.errors.code'),
            'code.unique' => __('platform.coupons.errors.code_taken'),
            'discount_type.*' => __('platform.coupons.errors.discount_type'),
            'discount_value.*' => __($input['discount_type'] === Coupon::TYPE_PERCENT ? 'platform.coupons.errors.percent' : 'platform.coupons.errors.fixed', [
                'max' => PlatformCoupons::FIXED_MAX,
            ]),
            'max_uses.*' => __('platform.coupons.errors.max_uses', ['max' => PlatformCoupons::MAX_USES_MAX]),
            'expires_at.*' => __('platform.coupons.errors.expires_at'),
            'note.*' => __('platform.coupons.errors.note', ['max' => PlatformCoupons::NOTE_MAX]),
        ]);

        if ($validator->fails()) {
            return redirect()->route('platform.coupons.index')
                ->withInput($request->only(self::FIELDS))
                ->withErrors($validator)
                ->with('toast', ['danger', (string) $validator->errors()->first()]);
        }

        $coupon = $this->coupons->create($input, $this->admin());

        return $this->back('success', __('platform.coupons.flash.created', ['code' => $coupon->code]));
    }

    public function disable(int $coupon): RedirectResponse
    {
        return $this->result($this->coupons->disable($this->coupon($coupon)), 'disabled');
    }

    public function enable(int $coupon): RedirectResponse
    {
        return $this->result($this->coupons->enable($this->coupon($coupon)), 'enabled');
    }

    private function coupon(int $id): Coupon
    {
        return Coupon::query()->findOrFail($id);
    }

    /** @param  'ok'|'unchanged'  $status */
    private function result(string $status, string $success): RedirectResponse
    {
        return $status === 'ok'
            ? $this->back('success', __('platform.coupons.flash.'.$success))
            : $this->back('danger', __('platform.coupons.flash.unchanged'));
    }

    private function back(string $type, string $message): RedirectResponse
    {
        return redirect()->route('platform.coupons.index')->with('toast', [$type, $message]);
    }

    private function row(Coupon $coupon): string
    {
        $datetime = __('common.datetime_format');
        $uses = $coupon->usesCount();

        [$status, $label] = match (true) {
            $coupon->isDisabled() => ['rejected', __('platform.coupons.status.disabled')],
            $coupon->isExpired() => ['expired', __('platform.coupons.status.expired')],
            $coupon->isExhausted() => ['pending', __('platform.coupons.status.exhausted')],
            default => ['paid', __('platform.coupons.status.active')],
        };

        $action = $coupon->isDisabled()
            ? LegacyView::render('platform/modules/coupons/enable_form', ['action' => e(route('platform.coupons.enable', $coupon->id))])
            : LegacyView::render('platform/modules/coupons/disable_form', ['action' => e(route('platform.coupons.disable', $coupon->id))]);

        $creator = $coupon->creator?->name;

        return '<tr>'
            .'<td data-label="'.e(__('platform.coupons.table.code')).'"><strong class="adm-num">'.self::text($coupon->code).'</strong>'
            .($coupon->note ? '<span class="adm-cell-sub">'.self::text($coupon->note).'</span>' : '')
            .($creator ? '<span class="adm-cell-sub">'.self::text(__('platform.coupons.created_by', ['name' => $creator])).'</span>' : '').'</td>'
            .'<td class="adm-num" data-label="'.e(__('platform.coupons.table.discount')).'">'.e($coupon->discountLabel()).'</td>'
            .'<td class="adm-num" data-label="'.e(__('platform.coupons.table.uses')).'">'
            .e($coupon->max_uses === null ? AdminUi::integer($uses) : AdminUi::integer($uses).' / '.AdminUi::integer($coupon->max_uses)).'</td>'
            .'<td class="adm-num" data-label="'.e(__('platform.coupons.table.expires')).'">'
            .e($coupon->expires_at?->copy()->setTimezone(config('app.timezone'))->translatedFormat($datetime) ?? __('platform.coupons.no_expiration')).'</td>'
            .'<td data-label="'.e(__('platform.coupons.table.status')).'">'.AdminUi::badge($status, $label).'</td>'
            .'<td data-label="'.e(__('platform.coupons.table.actions')).'">'.$action.'</td>'
            .'</tr>';
    }

    /** Texto do usuário: escapado e sem "{{" (não vira variável de outra view do LegacyView). */
    private static function text(string $value): string
    {
        return str_replace('{{', '{&#123;', e($value));
    }
}
