<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\BasePanelController;
use App\Models\PlatformAdmin;
use App\Support\LegacyView;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * Base da gestão da plataforma: mesmo shell/tema do /admin, com marca "Gestão", destaque próprio ([data-area=platform])
 * e menu filtrado pelos Gates do papel. Itens cuja rota ainda não existe (etapas futuras) não aparecem.
 */
abstract class PlatformController extends BasePanelController
{
    /** Quantos itens cabem na bottom nav do celular. */
    private const BOTTOM_NAV_LIMIT = 5;

    protected function admin(): PlatformAdmin
    {
        return auth('platform')->user();
    }

    /**
     * Menu completo da gestão: chave => [rota, Gate, ícone]. Os rótulos ficam em platform.nav.*.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    private function menuItems(): array
    {
        return [
            'dashboard' => ['platform.dashboard', 'platform.dashboard', 'bi-speedometer2'],
            'customers' => ['platform.customers.index', 'platform.customers.view', 'bi-people'],
            'raffles' => ['platform.raffles.index', 'platform.raffles.view', 'bi-ticket-detailed'],
            'finance' => ['platform.finance.index', 'platform.finance.view', 'bi-cash-coin'],
            'payments' => ['platform.payments.index', 'platform.payments.view', 'bi-credit-card'],
            'coupons' => ['platform.coupons.index', 'platform.coupons.manage', 'bi-tag'],
            'settings' => ['platform.settings.index', 'platform.settings.manage', 'bi-sliders'],
            'operations' => ['platform.operations.index', 'platform.operations.view', 'bi-activity'],
            'team' => ['platform.team.index', 'platform.team.manage', 'bi-person-badge'],
            'audit' => ['platform.audit.index', 'platform.audit.view', 'bi-journal-check'],
        ];
    }

    protected function modules(): array
    {
        $modules = [];
        foreach ($this->menuItems() as $key => [$routeName, $ability, $icon]) {
            if (! Route::has($routeName) || Gate::denies($ability)) {
                continue;
            }

            $modules[$key] = [
                'label' => __('platform.nav.'.$key),
                'short' => __('platform.nav.'.$key.'_short'),
                'link' => route($routeName),
                'icon' => $icon,
                'target' => '_self',
            ];
        }

        return $modules;
    }

    protected function bottomModules(): array
    {
        return array_slice($this->modules(), 0, self::BOTTOM_NAV_LIMIT, true);
    }

    protected function areaVars(): array
    {
        return [
            'brand' => __('platform.brand'),
            'home' => auth('platform')->check() ? route('platform.dashboard') : route('platform.login'),
            'robots' => 'noindex, nofollow, noarchive',
            'meta_description' => __('platform.meta_description'),
            'body_attrs' => ' data-area="platform"',
        ];
    }

    protected function shellVars(): array
    {
        $admin = $this->admin();

        return [
            'cta' => '',
            'user_name' => e($admin->shortName()),
            'user_meta' => '<span class="adm-user__role">'.e($admin->role->label()).'</span>',
            'avatar' => '<span class="adm-avatar adm-avatar--initials" aria-hidden="true">'.e($admin->initials()).'</span>',
            'user_menu' => LegacyView::render('platform/menu/user_menu', [
                'account_url' => e(route('platform.account.index')),
                'account_label' => e(__('platform.shell.account')),
                'logout_url' => e(route('platform.logout')),
            ]),
        ];
    }
}
