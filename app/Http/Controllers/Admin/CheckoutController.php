<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\GatewayUnavailableException;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Services\Gateways\CheckoutLink;
use App\Services\Gateways\PixCharge;
use App\Services\Gateways\Platform\PlatformGateway;
use App\Services\Gateways\Platform\PlatformGateways;
use App\Services\RaffleRelease;
use App\Services\ReleaseCoupons;
use App\Services\ReleaseFee;
use App\Support\AdminUi;
use App\Support\Cpf;
use App\Support\LegacyView;
use App\Support\Media;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Pagamento que o dono faz à plataforma para liberar a rifa (status 1 -> 2), no gateway ativo da plataforma
 * (PlatformGateways::active). Tela do painel: resumo (números × tarifa), cupom de desconto, Pix com QR + copia-e-cola,
 * link de cartão quando o gateway tem (supportsCheckout) e verificação do status (polling leve).
 * A liberação passa por RaffleRelease (status sempre da API). Cupom que cobre toda a tarifa libera a rifa sem gateway
 * (ReleaseCoupons::releaseIfFree).
 */
class CheckoutController extends PanelController
{
    /** Moeda da tarifa de liberação (cobrada em BRL em todos os gateways da plataforma). */
    private const FEE_CURRENCY = PlatformSetting::FEE_CURRENCY;

    public function index(int $raffleId, PlatformGateways $gateways, RaffleRelease $release, ReleaseCoupons $coupons): RedirectResponse|string
    {
        $raffle = $this->ownedRaffle($raffleId);

        if (! $raffle || $raffle->status !== Raffle::STATUS_AWAITING_PAYMENT) {
            return redirect('/admin/sortition');
        }

        // Suspensa pela gestão: não gera Pix/link de cartão nem libera por pagamento encontrado
        if ($raffle->isSuspended()) {
            return redirect('/admin/sortition?status=release_suspended');
        }

        if ($coupons->releaseIfFree($raffle)) {
            return redirect('/admin/sortition?status=coupon_released');
        }

        if ($release->sync($raffle)) {
            return redirect('/admin/sortition?status=mp_approved');
        }

        $gateway = $gateways->active();
        $amount = ReleaseFee::amount($raffle);
        $belowMinimum = $gateway !== null && $amount < $gateway->minimumAmount();
        $needsDocument = $gateway !== null && ! $belowMinimum && $gateway->requiresPayerDocument($raffle);
        $pix = $gateway !== null && ! $belowMinimum && ! $needsDocument ? $gateway->createReleasePix($raffle, $amount) : null;
        $checkout = $gateway !== null && ! $belowMinimum && $gateway->supportsCheckout()
            ? $gateway->createReleaseCheckout($raffle, $amount, url('/admin/'.$raffle->id.'/checkout/return'))
            : null;
        $fee = PlatformSetting::pricePerNumber();

        $breadcrumb = '<nav class="adm-breadcrumb" aria-label="'.e(__('admin.manage.breadcrumb')).'">'
            .'<a href="'.e(url('/admin/sortition')).'">'.e(__('admin.nav.raffles')).'</a>'
            .'<i class="bi bi-chevron-right" aria-hidden="true"></i><span aria-current="page">'.e($raffle->title).'</span></nav>';

        $content = LegacyView::render('admin/modules/checkout/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => $breadcrumb,
                'title' => e(__('admin.checkout.title')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('admin.checkout.subtitle')).'</p>',
                'actions' => '',
            ]),
            'data' => json_encode([
                'statusUrl' => url('/admin/'.$raffle->id.'/checkout/status'),
                'expiresAt' => $pix?->expiresAt?->toIso8601String(),
                'poll' => $pix !== null,
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'not_configured' => $this->gatewayNotice($gateway, $amount, $belowMinimum),
            'title_raffle' => e($raffle->title),
            'cover' => $this->cover($raffle),
            'draw_date' => e($raffle->draw_date
                ? __('admin.checkout.summary.draw', ['date' => $raffle->draw_date->copy()->setTimezone(config('app.timezone'))->translatedFormat(__('common.date_format'))])
                : __('admin.checkout.summary.no_draw')),
            'calc' => e(__('admin.checkout.summary.calc', [
                'count' => AdminUi::integer((int) $raffle->total_numbers),
                'fee' => Money::format($fee, self::FEE_CURRENCY),
            ])),
            'subtotal' => e(Money::format(round((int) $raffle->total_numbers * $fee, 2), self::FEE_CURRENCY)),
            'total_pay' => e(Money::format($amount, self::FEE_CURRENCY)),
            'fee_adjustment' => $this->feeAdjustment((int) $raffle->total_numbers * $fee, ReleaseFee::beforeDiscount($raffle)),
            'coupon_line' => $this->couponLine($raffle),
            'coupon' => $this->couponForm($raffle),
            'secure' => e($gateway ? __('admin.checkout.summary.secure', ['gateway' => $gateway->label()]) : __('admin.checkout.summary.secure_plain')),
            'badge_pending' => AdminUi::badge('pending', __('admin.checkout.state.pending')),
            'badge_paid' => AdminUi::badge('paid', __('admin.checkout.state.paid')),
            'badge_expired' => AdminUi::badge('expired', __('admin.checkout.state.expired')),
            'pix' => $this->pixBlock($raffle, $gateway, $pix, $needsDocument),
            'card' => $gateway !== null && $gateway->supportsCheckout() ? $this->cardBlock($gateway, $checkout) : '',
        ]);

        return $this->panel(__('admin.title.payment'), $content, 'sortition');
    }

    /**
     * CPF/CNPJ do pagador para o gateway que o exige (Asaas): gera o Pix e volta para a tela, que reaproveita a cobrança.
     * O documento não é guardado nem volta para a sessão.
     */
    public function pix(Request $request, int $raffleId, PlatformGateways $gateways): RedirectResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle || $raffle->status !== Raffle::STATUS_AWAITING_PAYMENT || $raffle->isSuspended()) {
            return redirect('/admin/sortition');
        }

        $checkoutUrl = '/admin/'.$raffle->id.'/checkout';
        $document = mb_substr((string) $request->input('document'), 0, 30);
        if (! Cpf::isValidDocument($document)) {
            return redirect($checkoutUrl)->with('toast', ['danger', __('admin.checkout.document.invalid')]);
        }

        $gateway = $gateways->active();
        $amount = ReleaseFee::amount($raffle);
        if ($gateway === null || $amount < $gateway->minimumAmount()
            || $gateway->createReleasePix($raffle, $amount, Cpf::digits($document)) === null) {
            return redirect($checkoutUrl)->with('toast', ['danger', __('admin.checkout.pix.unavailable_retry')]);
        }

        return redirect($checkoutUrl);
    }

    /**
     * Retorno do link de cartão do gateway: confere o pagamento informado (payment_id) ou procura pela referência,
     * sempre na API, e volta para Minhas Rifas.
     */
    public function returnFromCheckout(Request $request, int $raffleId, PlatformGateways $gateways, RaffleRelease $release): RedirectResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle) {
            return redirect('/admin/sortition');
        }

        $paymentId = mb_substr((string) $request->query('payment_id', ''), 0, 60);
        $gateway = $gateways->active();

        if ($paymentId !== '' && $gateway !== null && $raffle->status === Raffle::STATUS_AWAITING_PAYMENT) {
            try {
                $release->handlePayment($gateway, $paymentId);
            } catch (GatewayUnavailableException) {
                // A API falhou: o polling e o webhook conferem depois
            }
            $raffle->refresh();
        }

        $paid = $raffle->status !== Raffle::STATUS_AWAITING_PAYMENT || $release->sync($raffle);

        return redirect('/admin/sortition?status='.($paid ? 'mp_approved' : 'mp_not_approved'));
    }

    /** Aplica o cupom digitado pelo dono; se zerar a tarifa, a rifa é liberada na hora. */
    public function applyCoupon(Request $request, int $raffleId, ReleaseCoupons $coupons): RedirectResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle || $raffle->status !== Raffle::STATUS_AWAITING_PAYMENT) {
            return redirect('/admin/sortition');
        }

        $result = $coupons->apply($raffle, mb_substr((string) $request->input('code'), 0, 60));
        if ($result !== 'ok') {
            return redirect('/admin/'.$raffle->id.'/checkout')->with('toast', ['danger', __('admin.checkout.coupon.errors.'.$result)]);
        }

        if ($coupons->releaseIfFree($raffle)) {
            return redirect('/admin/sortition?status=coupon_released');
        }

        return redirect('/admin/'.$raffle->id.'/checkout')->with('toast', ['success', __('admin.checkout.coupon.applied')]);
    }

    public function removeCoupon(int $raffleId, ReleaseCoupons $coupons): RedirectResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle || $raffle->status !== Raffle::STATUS_AWAITING_PAYMENT) {
            return redirect('/admin/sortition');
        }

        $coupons->remove($raffle);

        return redirect('/admin/'.$raffle->id.'/checkout')->with('toast', ['success', __('admin.checkout.coupon.removed')]);
    }

    /** Aviso no topo: nenhum gateway configurado ou taxa abaixo do mínimo do gateway ativo. */
    private function gatewayNotice(?PlatformGateway $gateway, float $amount, bool $belowMinimum): string
    {
        if ($gateway !== null && ! $belowMinimum) {
            return '';
        }

        $message = $gateway === null
            ? __('admin.checkout.not_configured')
            : __('admin.checkout.below_minimum', [
                'amount' => Money::format($amount, self::FEE_CURRENCY),
                'gateway' => $gateway->label(),
                'minimum' => Money::format($gateway->minimumAmount(), self::FEE_CURRENCY),
            ]);

        return LegacyView::render('admin/components/notice', [
            'tone' => 'pending',
            'role' => 'status',
            'icon' => 'bi-exclamation-triangle-fill',
            'message' => e($message),
        ]);
    }

    /** Pix com QR + copia-e-cola; o formulário do CPF/CNPJ quando o gateway o exige; ou o aviso de indisponível. */
    private function pixBlock(Raffle $raffle, ?PlatformGateway $gateway, ?PixCharge $pix, bool $needsDocument): string
    {
        if ($needsDocument && $gateway !== null) {
            return LegacyView::render('admin/modules/checkout/payer_document', [
                'action' => e(url('/admin/'.$raffle->id.'/checkout/pix')),
                'intro' => e(__('admin.checkout.document.intro', ['gateway' => $gateway->label()])),
            ]);
        }

        if ($pix === null) {
            $message = $gateway !== null && $gateway->supportsCheckout() ? 'admin.checkout.pix.unavailable' : 'admin.checkout.pix.unavailable_retry';

            return '<p class="adm-muted-note">'.e(__($message)).'</p>';
        }

        return LegacyView::render('admin/payments/platform/pix', [
            'qr_image' => $pix->qrCodeBase64 === '' ? '' : '<img class="adm-pix__qr" src="data:image/png;base64,'.e($pix->qrCodeBase64)
                .'" width="220" height="220" alt="'.e(__('admin.checkout.pix.qr_alt')).'">',
            'qr_code' => e($pix->qrCode),
            'expires' => $pix->expiresAt
                ? e(__('admin.checkout.pix.expires', ['time' => $pix->expiresAt->setTimezone(config('app.timezone'))->translatedFormat(__('common.datetime_format'))]))
                : '',
        ]);
    }

    /** Cartão: link de pagamento do gateway (só para gateways com checkout). */
    private function cardBlock(PlatformGateway $gateway, ?CheckoutLink $checkout): string
    {
        $body = $checkout !== null
            ? '<a class="adm-btn adm-btn--primary" href="'.e($checkout->url).'" rel="noopener"><i class="bi bi-credit-card" aria-hidden="true"></i>'
                .e(__('admin.checkout.card.button', ['gateway' => $gateway->label()])).'</a>'
            : '<p class="adm-muted-note">'.e(__('admin.checkout.card.unavailable')).'</p>';

        return LegacyView::render('admin/payments/platform/card', [
            'title' => e(__('admin.checkout.card.title', ['gateway' => $gateway->label()])),
            'hint' => e(__('admin.checkout.card.hint', ['gateway' => $gateway->label()])),
            'body' => $body,
        ]);
    }

    /** Capa da rifa (primeira foto) ou ícone de presente quando não há foto. */
    private function cover(Raffle $raffle): string
    {
        $photo = $raffle->photosList()[0] ?? null;

        if (! Media::exists($photo)) {
            return '<i class="bi bi-gift"></i>';
        }

        return '<img src="'.e(Media::url($photo)).'" alt="" loading="lazy">';
    }

    /** Linha do desconto no resumo (só com cupom que ainda vale). */
    private function couponLine(Raffle $raffle): string
    {
        $coupon = $raffle->usableCoupon();
        $discount = ReleaseFee::discount($raffle);
        if (! $coupon || $discount <= 0) {
            return '';
        }

        return '<div class="adm-checkout__discount"><dt>'.e(__('admin.checkout.coupon.line', ['code' => $coupon->code])).'</dt>'
            .'<dd class="adm-num">− '.e(Money::format($discount, self::FEE_CURRENCY)).'</dd></div>';
    }

    /** Formulário do cupom: campo para aplicar ou o cupom aplicado com o botão de remover. */
    private function couponForm(Raffle $raffle): string
    {
        $coupon = $raffle->coupon_id ? $raffle->coupon : null;

        if ($coupon) {
            return LegacyView::render('admin/modules/checkout/coupon_applied', [
                'action' => e(url('/admin/'.$raffle->id.'/checkout/coupon/remove')),
                'code' => e($coupon->code),
                'discount' => e($coupon->discountLabel()),
                'notice' => $coupon->isUsable() ? '' : '<p class="adm-hint adm-hint--danger">'.e(__('admin.checkout.coupon.no_longer_valid')).'</p>',
            ]);
        }

        return LegacyView::render('admin/modules/checkout/coupon_form', [
            'action' => e(url('/admin/'.$raffle->id.'/checkout/coupon')),
        ]);
    }

    /** Linha do resumo explicando quando o mínimo ou o teto mudaram o total (números × tarifa). */
    private function feeAdjustment(float $base, float $total): string
    {
        $base = round($base, 2);

        if ($total > $base) {
            $label = __('admin.checkout.summary.minimum', ['amount' => Money::format(PlatformSetting::releaseFeeMinimum(), self::FEE_CURRENCY)]);
        } elseif ($total < $base) {
            $label = __('admin.checkout.summary.cap', ['percent' => Money::percent(PlatformSetting::releaseFeeCapPercent())]);
        } else {
            return '';
        }

        return '<div><dt>'.e(__('admin.checkout.summary.adjustment')).'</dt><dd>'.e($label).'</dd></div>';
    }

    /** Verificação do pagamento (botão "Já paguei" e polling): {status: paid|pending, redirect?}. */
    public function status(int $raffleId, RaffleRelease $release): JsonResponse
    {
        $raffle = $this->ownedRaffle($raffleId);
        if (! $raffle) {
            return response()->json(['status' => 'not_found'], 404);
        }

        if ($raffle->isSuspended() && $raffle->status === Raffle::STATUS_AWAITING_PAYMENT) {
            return response()->json([
                'status' => 'suspended',
                'message' => __('admin.raffles.flash.release_suspended'),
                'redirect' => url('/admin/sortition?status=release_suspended'),
            ], 423);
        }

        $paid = $raffle->status !== Raffle::STATUS_AWAITING_PAYMENT || $release->sync($raffle);

        return response()->json([
            'status' => $paid ? 'paid' : 'pending',
            'message' => __($paid ? 'admin.raffles.flash.mp_approved' : 'admin.checkout.state.still_pending'),
            'redirect' => $paid ? url('/admin/sortition?status=mp_approved') : null,
        ]);
    }
}
