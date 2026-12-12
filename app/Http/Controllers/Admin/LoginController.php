<?php

namespace App\Http\Controllers\Admin;

use App\Models\Customer;
use App\Models\PlatformSetting;
use App\Services\Platform\CustomerImpersonation;
use App\Support\LegacyView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Throwable;

class LoginController extends PanelController
{
    /** Login + cadastro (abas), tela dividida com a marca. ?tab=register abre o cadastro. */
    public function show(Request $request, string $errorMessage = ''): string
    {
        $status = $errorMessage !== '' ? $this->danger(e($errorMessage)) : $this->statusMessage($request, [
            'created' => ['success', e(__('admin.auth.flash.created'))],
            'duplicated' => ['danger', e(__('admin.auth.flash.duplicated'))],
            'invalid_user' => ['danger', e(__('admin.auth.flash.invalid_user'))],
            'blocked' => ['danger', e(__('admin.auth.flash.blocked'))],
            'password_reset' => ['success', e(__('admin.auth.flash.password_reset'))],
        ]);

        $draft = $this->pendingDraft($request);
        if ($draft !== null && $errorMessage === '') {
            $message = $draft === '' ? __('admin.auth.register.draft_untitled') : __('admin.auth.register.draft', ['title' => $draft]);
            $status = LegacyView::render('admin/components/notice', [
                'tone' => 'paid', 'role' => 'status', 'icon' => 'bi-magic', 'message' => e($message),
            ]).$status;
        }

        $tab = $request->query('tab') === 'register' || $request->query('status') === 'duplicated' || ($draft !== null && $request->query('tab') !== 'login')
            ? 'register' : 'login';

        $content = LegacyView::render('admin/modules/register/form', [
            'tab' => $tab,
            'status' => $status,
            'brand' => LegacyView::render('admin/modules/register/brand'),
            'formLogin' => LegacyView::render('admin/modules/register/login', ['email' => e((string) $request->input('email', ''))]),
            'formRegister' => LegacyView::render('admin/modules/register/register'),
        ]);

        return $this->renderMaster(__('admin.auth.title'), $content);
    }

    public function login(Request $request): RedirectResponse|string
    {
        $customer = Customer::query()->where('email', (string) $request->input('email'))->first();

        if (! $customer || ! $customer->password || ! Hash::check((string) $request->input('password'), $customer->password)) {
            return $this->show($request, __('admin.auth.flash.invalid_user'));
        }

        if ($customer->isBlocked()) {
            return $this->show($request, __('admin.auth.flash.blocked'));
        }

        return $this->signIn($request, $customer);
    }

    /**
     * Rifa montada no simulador da home esperando o login: título do rascunho ('' sem título), ou null se não houver.
     * O middleware de autenticação guarda a URL de criação (com ?title=&numbers=&price=) em url.intended.
     */
    private function pendingDraft(Request $request): ?string
    {
        $intended = (string) $request->session()->get('url.intended', '');
        if ($intended === '' || parse_url($intended, PHP_URL_PATH) !== '/admin/sortition/create') {
            return null;
        }

        parse_str((string) parse_url($intended, PHP_URL_QUERY), $query);

        return trim(mb_substr((string) ($query['title'] ?? ''), 0, 80));
    }

    /** A tela de login não usa o shell do painel (sem toasts): aviso inline. $message já escapada. */
    protected function alert(string $type, string $message): string
    {
        return LegacyView::render('admin/components/notice', [
            'tone' => $type === 'success' ? 'paid' : 'danger',
            'role' => $type === 'success' ? 'status' : 'alert',
            'icon' => $type === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-octagon-fill',
            'message' => $message,
        ]);
    }

    public function logout(Request $request): RedirectResponse
    {
        // Saída durante o "entrar como dono": encerra e audita a sessão da gestão como dono
        if (app(CustomerImpersonation::class)->stop() !== null) {
            return redirect('/admin/login');
        }

        Auth::guard('admin')->logout();

        return redirect('/admin/login');
    }

    /** Login com o botão "Entrar com Google" (Google Identity Services). */
    public function loginGoogle(Request $request): RedirectResponse|string
    {
        $credential = (string) $request->input('credential');
        $csrf = (string) $request->input('g_csrf_token');

        if ($credential === '' || $csrf === '' || $csrf !== (string) $request->cookie('g_csrf_token')) {
            return redirect('/admin/login');
        }

        try {
            $payload = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $credential])->json();
        } catch (Throwable) {
            $payload = null;
        }

        if (empty($payload['email']) || ($payload['aud'] ?? null) !== config('services.google.client_id')) {
            return $this->show($request, __('admin.auth.flash.google_error'));
        }

        $customer = Customer::query()->firstOrCreate(
            ['email' => $payload['email']],
            ['name' => $payload['name'] ?? $payload['email'], 'photo' => $payload['picture'] ?? null]
        );

        if ($customer->isBlocked()) {
            return $this->show($request, __('admin.auth.flash.blocked'));
        }

        return $this->signIn($request, $customer);
    }

    public function accountRecovery(): string
    {
        $content = LegacyView::render('admin/modules/register/account-recovery', [
            'brand' => LegacyView::render('admin/modules/register/brand'),
            'support_url' => e(PlatformSetting::supportUrl()),
        ]);

        return $this->renderMaster(__('admin.auth.recovery.title'), $content);
    }

    /**
     * Cadastro pelo formulário da tela de login (POST /newCustomer).
     * A conta nova já entra logada e segue para onde a pessoa ia (ex.: criar a rifa do simulador).
     */
    public function register(Request $request): RedirectResponse
    {
        $email = trim((string) $request->input('email'));
        $name = trim((string) $request->input('username'));
        $phone = Customer::onlyDigitsPhone($request->input('phone'));
        $password = Hash::make((string) $request->input('password'));

        if ($email === '' || $name === '' || Customer::query()->where('email', $email)->exists()) {
            return redirect('/admin/login?status=duplicated');
        }

        // Colaborador que já se cadastrou só com telefone: completa o cadastro
        $existing = $phone !== '' ? Customer::query()->where('phone', $phone)->first() : null;
        if ($existing) {
            if (! empty($existing->email) || $existing->isBlocked()) {
                return redirect('/admin/login?status=duplicated');
            }

            $existing->update(['email' => $email, 'name' => $name, 'password' => $password]);

            return $this->signIn($request, $existing);
        }

        $customer = Customer::query()->create(['email' => $email, 'name' => $name, 'phone' => $phone, 'password' => $password]);

        return $this->signIn($request, $customer);
    }

    /** Login normal do dono: descarta qualquer "entrar como" pendente e registra o último acesso. */
    private function signIn(Request $request, Customer $customer): RedirectResponse
    {
        $request->session()->forget(CustomerImpersonation::SESSION_KEY);
        Auth::guard('admin')->login($customer);
        $request->session()->regenerate();
        $customer->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended('/admin');
    }
}
