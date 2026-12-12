<?php

namespace App\Http\Controllers\Platform;

use App\Http\Middleware\EnsurePlatformAdminIsActive;
use App\Models\PlatformAdmin;
use App\Services\Platform\CustomerImpersonation;
use App\Services\PlatformAudit;
use App\Support\LegacyView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Login da gestão. Mensagem sempre genérica (não revela se o e-mail existe nem se a conta está desativada),
 * 5 tentativas por minuto por e-mail + IP, sem cadastro e sem "esqueci a senha" público.
 */
class LoginController extends PlatformController
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    /** Hash conferido quando o e-mail não existe: o tempo de resposta não denuncia contas válidas. */
    private const DUMMY_HASH = '$2y$10$oHjvUCKfkBJBpwL/b9SOY.TrsGldRn29yIoSAuLhtzT54rEARuIZK';

    public function show(Request $request): RedirectResponse|string
    {
        if (auth('platform')->user()?->isDisabled() === false) {
            return redirect()->route('platform.dashboard');
        }

        $notice = $request->session()->get(EnsurePlatformAdminIsActive::LOGIN_NOTICE_KEY);

        return $this->form(notice: in_array($notice, ['expired', 'password_set'], true) ? __('platform.auth.notice.'.$notice) : '');
    }

    public function login(Request $request): RedirectResponse|Response
    {
        $email = Str::lower(trim((string) $request->input('email')));
        $password = (string) $request->input('password');
        $throttleKey = 'platform-login:'.sha1($email.'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $message = __('platform.auth.throttled', ['seconds' => RateLimiter::availableIn($throttleKey)]);

            return response($this->form($message, $email), 429);
        }

        $admin = $email === '' ? null : PlatformAdmin::query()->where('email', $email)->first();
        $passwordMatches = Hash::check($password, $admin?->password ?? self::DUMMY_HASH);

        if (! $admin || ! $passwordMatches || $admin->isDisabled()) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);
            PlatformAudit::record('login_failed', $admin, [
                'email' => Str::limit($email, 120, ''),
                'reason' => match (true) {
                    ! $admin => 'unknown_email',
                    ! $passwordMatches => 'wrong_password',
                    default => 'disabled',
                },
            ]);

            return response($this->form(__('platform.auth.invalid'), $email));
        }

        RateLimiter::clear($throttleKey);
        Auth::guard('platform')->login($admin);
        $request->session()->regenerate();
        EnsurePlatformAdminIsActive::remember($request, $admin);

        $admin->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();
        PlatformAudit::record('login', $admin, [], $admin);

        return redirect()->route('platform.dashboard');
    }

    public function logout(Request $request): RedirectResponse
    {
        app(CustomerImpersonation::class)->stop();
        PlatformAudit::record('logout', $this->admin(), [], $this->admin());

        Auth::guard('platform')->logout();
        $request->session()->forget([EnsurePlatformAdminIsActive::LAST_ACTIVITY_KEY, EnsurePlatformAdminIsActive::PASSWORD_HASH_KEY]);
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();

        return redirect()->route('platform.login');
    }

    /** $error e $notice = texto puro (escapados aqui). */
    private function form(string $error = '', string $email = '', string $notice = ''): string
    {
        $content = LegacyView::render('platform/modules/auth/login', [
            'action' => e(route('platform.login.attempt')),
            'email' => e($email),
            'status' => match (true) {
                $error !== '' => $this->danger(e($error)),
                $notice !== '' => $this->success(e($notice)),
                default => '',
            },
        ]);

        return $this->renderMaster(__('platform.auth.title'), $content);
    }

    /** A tela de login não usa o shell (sem toasts): aviso inline. $message já escapada. */
    protected function alert(string $type, string $message): string
    {
        return LegacyView::render('admin/components/notice', [
            'tone' => $type === 'success' ? 'paid' : 'danger',
            'role' => $type === 'success' ? 'status' : 'alert',
            'icon' => $type === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-octagon-fill',
            'message' => $message,
        ]);
    }
}
