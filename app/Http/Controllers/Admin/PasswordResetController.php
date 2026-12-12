<?php

namespace App\Http\Controllers\Admin;

use App\Models\Customer;
use App\Support\LegacyView;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Nova senha do dono pelo link do e-mail (enviado pela equipe da plataforma; não há "esqueci a senha" automático no /admin).
 * Token do broker "customers" (60 min). Conta bloqueada pode trocar a senha, mas continua sem entrar.
 */
class PasswordResetController extends PanelController
{
    private const MIN_LENGTH = 8;

    public function show(Request $request, string $token = '', string $errorMessage = ''): string
    {
        $content = LegacyView::render('admin/modules/register/reset-password', [
            'brand' => LegacyView::render('admin/modules/register/brand'),
            'status' => $errorMessage === '' ? '' : LegacyView::render('admin/components/notice', [
                'tone' => 'danger', 'role' => 'alert', 'icon' => 'bi-exclamation-octagon-fill', 'message' => e($errorMessage),
            ]),
            'action' => e(route('admin.password.update')),
            'token' => e($token),
            'email' => e((string) $request->input('email', '')),
            'min' => self::MIN_LENGTH,
        ]);

        return $this->renderMaster(__('admin.password_reset.title'), $content);
    }

    public function update(Request $request): RedirectResponse|string
    {
        $token = (string) $request->input('token');
        $password = (string) $request->input('password');

        if (mb_strlen($password) < self::MIN_LENGTH || $password !== (string) $request->input('password_confirmation')) {
            return $this->show($request, $token, __('admin.password_reset.invalid_password', ['min' => self::MIN_LENGTH]));
        }

        $status = Password::broker('customers')->reset(
            ['email' => (string) $request->input('email'), 'token' => $token, 'password' => $password],
            function (Customer $customer, string $password): void {
                $customer->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
                event(new PasswordReset($customer));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return $this->show($request, $token, __('admin.password_reset.invalid_token'));
        }

        return redirect('/admin/login?status=password_reset');
    }
}
