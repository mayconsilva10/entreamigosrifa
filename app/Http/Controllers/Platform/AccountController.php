<?php

namespace App\Http\Controllers\Platform;

use App\Http\Middleware\EnsurePlatformAdminIsActive;
use App\Services\PlatformAudit;
use App\Support\LegacyView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Minha conta (todos os papéis): trocar a senha e sair de todos os outros dispositivos. As duas ações pedem a senha atual
 * e mudam o hash da senha, então as outras sessões caem no próximo clique (EnsurePlatformAdminIsActive); a atual continua.
 * Auditado como account.password_changed / account.sessions_revoked (nunca com a senha).
 */
class AccountController extends PlatformController
{
    public function index(): string
    {
        $admin = $this->admin();
        $datetime = __('common.datetime_format');

        $content = LegacyView::render('platform/modules/account/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('platform.account.title')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('platform.account.subtitle')).'</p>',
                'actions' => '',
            ]),
            'name' => str_replace('{{', '{&#123;', e($admin->name)),
            'email' => e($admin->email),
            'role' => e($admin->role->label()),
            'last_login' => e($admin->last_login_at?->translatedFormat($datetime) ?? '—'),
            'last_ip' => e($admin->last_login_ip ?? '—'),
            'idle' => e(trans_choice('platform.account.sessions.idle', (int) (EnsurePlatformAdminIsActive::idleSeconds() / 60), ['count' => (int) (EnsurePlatformAdminIsActive::idleSeconds() / 60)])),
            'password_action' => e(route('platform.account.password')),
            'sessions_action' => e(route('platform.account.sessions')),
        ]);

        return $this->panel(__('platform.account.title'), $content, 'account');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $admin = $this->admin();
        $validator = Validator::make($request->only(['current_password', 'password', 'password_confirmation']), [
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', PasswordSetupController::rule()],
        ]);

        if ($validator->fails()) {
            return $this->back('danger', (string) $validator->errors()->first());
        }

        if (! Hash::check((string) $request->input('current_password'), $admin->password)) {
            return $this->back('danger', __('platform.account.flash.wrong_password'));
        }

        $admin->forceFill(['password' => (string) $request->input('password')])->save();
        EnsurePlatformAdminIsActive::remember($request, $admin);
        PlatformAudit::record('account.password_changed', $admin);

        return $this->back('success', __('platform.account.flash.password_changed'));
    }

    public function logoutOtherDevices(Request $request): RedirectResponse
    {
        $admin = $this->admin();
        $password = (string) $request->input('current_password');

        if ($password === '' || ! Hash::check($password, $admin->password)) {
            return $this->back('danger', __('platform.account.flash.wrong_password'));
        }

        Auth::guard('platform')->logoutOtherDevices($password);
        EnsurePlatformAdminIsActive::remember($request, $admin->refresh());
        PlatformAudit::record('account.sessions_revoked', $admin);

        return $this->back('success', __('platform.account.flash.sessions_revoked'));
    }

    private function back(string $type, string $message): RedirectResponse
    {
        return redirect()->route('platform.account.index')->with('toast', [$type, $message]);
    }
}
