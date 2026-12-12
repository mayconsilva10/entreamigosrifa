<?php

namespace App\Http\Controllers\Platform;

use App\Http\Middleware\EnsurePlatformAdminIsActive;
use App\Models\PlatformAdmin;
use App\Services\Platform\PlatformTeam;
use App\Services\PlatformAudit;
use App\Support\LegacyView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Definição de senha pelo link do convite ou da redefinição feita por um Owner (uso único, 24 h; broker "platform_admins").
 * Token, e-mail ou usuário desativado inválidos = 404 (não revela que a gestão existe nem quem é da equipe).
 * Não entra automaticamente: volta ao login com aviso. Auditado como team.password_set (autor = o próprio usuário).
 */
class PasswordSetupController extends PlatformController
{
    public function show(Request $request, string $token): string
    {
        $admin = $this->adminWithValidToken((string) $request->query('email'), $token);

        return $this->form($admin, $token);
    }

    public function store(Request $request): RedirectResponse|Response
    {
        $token = (string) $request->input('token');
        $admin = $this->adminWithValidToken((string) $request->input('email'), $token);

        $validator = Validator::make($request->only(['password', 'password_confirmation']), [
            'password' => ['required', 'string', 'confirmed', self::rule()],
        ]);

        if ($validator->fails()) {
            return response($this->form($admin, $token, (string) $validator->errors()->first()), 422);
        }

        $status = Password::broker(PlatformTeam::BROKER)->reset([
            'email' => $admin->email,
            'token' => $token,
            'password' => (string) $request->input('password'),
        ], function (PlatformAdmin $user, string $password): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            PlatformAudit::record('team.password_set', $user, [], $user);
        });

        abort_unless($status === Password::PASSWORD_RESET, 404);

        return redirect()->route('platform.login')->with(EnsurePlatformAdminIsActive::LOGIN_NOTICE_KEY, 'password_set');
    }

    /** Regra de senha da equipe da gestão (também usada em Minha conta). */
    public static function rule(): PasswordRule
    {
        return PasswordRule::min(10)->letters()->numbers();
    }

    private function adminWithValidToken(string $email, string $token): PlatformAdmin
    {
        $admin = $email === '' ? null : PlatformAdmin::query()->where('email', Str::lower(trim($email)))->first();

        abort_if($admin === null || $admin->isDisabled() || $token === '', 404);
        abort_unless(Password::broker(PlatformTeam::BROKER)->tokenExists($admin, $token), 404);

        return $admin;
    }

    /** $error = texto puro (escapado aqui). */
    private function form(PlatformAdmin $admin, string $token, string $error = ''): string
    {
        $content = LegacyView::render('platform/modules/auth/password', [
            'action' => e(route('platform.password.setup.store')),
            'token' => e($token),
            'email' => e($admin->email),
            'name' => str_replace('{{', '{&#123;', e($admin->shortName())),
            'status' => $error === '' ? '' : $this->danger(e($error)),
        ]);

        return $this->renderMaster(__('platform.password_setup.title'), $content);
    }

    /** Tela fora do shell (sem toasts): aviso inline, como o login. $message já escapada. */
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
