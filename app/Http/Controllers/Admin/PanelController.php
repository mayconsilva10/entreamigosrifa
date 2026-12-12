<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BasePanelController;
use App\Models\Customer;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Services\MercadoPago;
use App\Services\Platform\CustomerImpersonation;
use App\Support\AdminUi;
use App\Support\GlobalNotice;
use App\Support\LegacyView;
use App\Support\Money;

/**
 * Base do painel /admin: menu, marca e usuário do dono da rifa. Layout, paginação e alertas vêm de BasePanelController.
 */
abstract class PanelController extends BasePanelController
{
    protected function customer(): Customer
    {
        return auth('admin')->user();
    }

    /** Rifa do cliente logado ou null. */
    protected function ownedRaffle($id): ?Raffle
    {
        return Raffle::query()->where('id', $id)->where('customer_id', $this->customer()->id)->first();
    }

    /** Aviso de rifa aguardando liberação (Dashboard e Minhas Rifas): com uma rifa, leva direto ao pagamento dela. */
    protected function releaseBanner(): string
    {
        $awaiting = Raffle::query()
            ->where('customer_id', $this->customer()->id)
            ->where('status', Raffle::STATUS_AWAITING_PAYMENT)
            ->notSuspended()
            ->latest('id')
            ->get();

        if ($awaiting->isEmpty()) {
            return '';
        }

        if ($awaiting->count() === 1) {
            $raffle = $awaiting->first();
            $amount = Money::format(MercadoPago::releaseAmount($raffle), PlatformSetting::FEE_CURRENCY);
            $title = __('admin.raffles.release.title_one', ['title' => $raffle->title]);
            $text = __('admin.raffles.release.text_one', ['amount' => $amount]);
            $cta = __('admin.raffles.release.cta_one', ['amount' => $amount]);
            $link = url('/admin/'.$raffle->id.'/checkout');
        } else {
            $title = __('admin.raffles.release.title_many', ['count' => AdminUi::integer($awaiting->count())]);
            $text = __('admin.raffles.release.text_many');
            $cta = __('admin.raffles.release.cta_many');
            $link = url('/admin/sortition?status=aguardando');
        }

        return '<section class="adm-card adm-release" aria-labelledby="adm-release-title">'
            .'<span class="adm-release__icon" aria-hidden="true"><i class="bi bi-unlock"></i></span>'
            .'<div class="adm-release__body">'
            .'<h2 class="adm-release__title" id="adm-release-title">'.$this->placeholderSafe($title).'</h2>'
            .'<p class="adm-release__text">'.e($text).'</p>'
            .'<p class="adm-release__steps"><i class="bi bi-shield-check" aria-hidden="true"></i>'.e(__('admin.raffles.release.steps')).'</p>'
            .'</div>'
            .'<a class="adm-btn adm-btn--primary adm-release__cta" href="'.e($link).'"><i class="bi bi-credit-card" aria-hidden="true"></i>'.e($cta).'</a>'
            .'</section>';
    }

    /** Escapa o texto e as chaves, para um título com "{{...}}" não ser trocado por outro placeholder do LegacyView. */
    protected function placeholderSafe(string $text): string
    {
        return strtr(e($text), ['{' => '&#123;', '}' => '&#125;']);
    }

    /**
     * Itens do menu (sidebar no desktop, bottom nav no mobile).
     *
     * @return array<string, array{label: string, short: string, link: string, icon: string, target: string}>
     */
    protected function modules(): array
    {
        return [
            'dashboard' => ['label' => __('admin.nav.dashboard'), 'short' => __('admin.nav.dashboard'), 'link' => url('/admin'), 'icon' => 'bi-speedometer2', 'target' => '_self'],
            'sortition' => ['label' => __('admin.nav.raffles'), 'short' => __('admin.nav.raffles_short'), 'link' => url('/admin/sortition'), 'icon' => 'bi-ticket-detailed', 'target' => '_self'],
            'settings' => ['label' => __('admin.nav.settings'), 'short' => __('admin.nav.settings_short'), 'link' => url('/admin/customer/profile'), 'icon' => 'bi-gear', 'target' => '_self'],
            'support' => ['label' => __('admin.nav.support'), 'short' => __('admin.nav.support'), 'link' => PlatformSetting::supportUrl(), 'icon' => 'bi-headset', 'target' => '_blank'],
        ];
    }

    protected function areaVars(): array
    {
        return [
            'brand' => __('admin.brand'),
            'home' => url('/admin'),
            'robots' => 'noindex, nofollow',
            'meta_description' => __('admin.meta_description'),
            'body_attrs' => '',
        ];
    }

    /** Faixa "Você está vendo como Fulano — Voltar para a gestão" (sem o caminho da gestão: o botão posta em /admin/impersonation/leave). */
    protected function shellBanner(): string
    {
        $notice = GlobalNotice::admin();
        if (! app(CustomerImpersonation::class)->active()) {
            return $notice;
        }

        return $notice.LegacyView::render('admin/components/impersonation_banner', [
            'text' => e(__('admin.impersonation.banner', ['name' => $this->customer()->name])),
            'action' => e(route('admin.impersonation.leave')),
        ]);
    }

    protected function shellVars(): array
    {
        $customer = $this->customer();

        return [
            'cta' => LegacyView::render('admin/menu/sidebar/cta'),
            'user_name' => e($customer->shortName()),
            'user_meta' => '',
            'avatar' => '<img class="adm-avatar" src="'.e($customer->photoUrl()).'" alt="" width="32" height="32">',
            'user_menu' => LegacyView::render('admin/menu/topbar/user_menu'),
        ];
    }
}
