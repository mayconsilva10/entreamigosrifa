<?php

namespace App\Http\Middleware;

use App\Models\PlatformAdmin;
use App\Services\Platform\CustomerImpersonation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autenticação da gestão (substitui "auth:platform"): sem login no guard "platform" = 404, nunca redirect
 * (o redirect mostraria que o painel existe). Usuário desativado tem a sessão encerrada e também recebe 404.
 * Sessão da gestão: expira após rifa.platform_idle_minutes sem uso (volta ao login com aviso) e cai quando a senha
 * muda em outro lugar (trocar senha / "sair de todos os dispositivos"), pois o hash guardado na sessão deixa de bater.
 * Define "platform" como guard padrão da requisição, para Gates e $request->user() usarem o PlatformAdmin.
 */
class EnsurePlatformAdminIsActive
{
    public const LAST_ACTIVITY_KEY = 'platform_last_activity';

    public const PASSWORD_HASH_KEY = 'platform_password_hash';

    /** Aviso exibido no login (expired | password_set). */
    public const LOGIN_NOTICE_KEY = 'platform_login_notice';

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('platform');
        $admin = $guard->user();

        if ($admin === null) {
            abort(404);
        }

        if ($admin->isDisabled()) {
            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(404);
        }

        $session = $request->session();
        $stored = $session->get(self::PASSWORD_HASH_KEY);
        $sameAdmin = is_string($stored) && str_starts_with($stored, $admin->getKey().':');

        if ($sameAdmin && ! hash_equals($stored, self::passwordFingerprint($admin))) {
            self::endSession($request);
            abort(404);
        }

        $lastActivity = $sameAdmin ? (int) $session->get(self::LAST_ACTIVITY_KEY, 0) : 0;
        if ($lastActivity > 0 && now()->getTimestamp() - $lastActivity > self::idleSeconds()) {
            self::endSession($request);
            $session->flash(self::LOGIN_NOTICE_KEY, 'expired');

            return redirect()->route('platform.login');
        }

        self::remember($request, $admin);
        Auth::shouldUse('platform');

        return $next($request);
    }

    /** Marca a sessão como ativa agora e guarda a impressão da senha atual (login, troca de senha). */
    public static function remember(Request $request, PlatformAdmin $admin): void
    {
        $request->session()->put([
            self::LAST_ACTIVITY_KEY => now()->getTimestamp(),
            self::PASSWORD_HASH_KEY => self::passwordFingerprint($admin),
        ]);
    }

    /**
     * "id:HMAC do hash da senha": muda quando a senha é trocada ou re-hasheada; nunca guarda o hash em si na sessão.
     * Sessão de outro usuário (novo login na mesma sessão) não é comparada: recomeça a contagem.
     */
    public static function passwordFingerprint(PlatformAdmin $admin): string
    {
        return $admin->getKey().':'.hash_hmac('sha256', (string) $admin->getAuthPassword(), (string) config('app.key'));
    }

    public static function idleSeconds(): int
    {
        return max(1, (int) config('rifa.platform_idle_minutes', 30)) * 60;
    }

    /** Sai da gestão (e do "entrar como dono", se aberto) sem derrubar outras áreas da sessão. */
    private static function endSession(Request $request): void
    {
        app(CustomerImpersonation::class)->stop();
        Auth::guard('platform')->logout();
        $request->session()->forget([self::LAST_ACTIVITY_KEY, self::PASSWORD_HASH_KEY]);
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();
    }
}
