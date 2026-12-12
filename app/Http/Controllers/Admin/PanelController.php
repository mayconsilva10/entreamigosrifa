<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BasePanelController;
use App\Models\Customer;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Services\Platform\CustomerImpersonation;
use App\Support\GlobalNotice;
use App\Support\LegacyView;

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
