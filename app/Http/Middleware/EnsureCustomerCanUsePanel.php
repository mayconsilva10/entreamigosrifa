<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use App\Services\Platform\CustomerImpersonation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Depois de "auth:admin": dono bloqueado pela gestão tem a sessão do /admin encerrada no próximo request;
 * sessão "entrar como dono" (que pode abrir um dono bloqueado, para investigação) cai quando o usuário da gestão sai, é desativado ou perde a permissão.
 * Só o guard "admin" é deslogado (a sessão do colaborador e a da gestão continuam).
 */
class EnsureCustomerCanUsePanel
{
    public function __construct(private CustomerImpersonation $impersonation) {}

    public function handle(Request $request, Closure $next): Response
    {
        $customer = Auth::guard('admin')->user();

        if ($this->impersonation->data() !== null && ! ($this->impersonation->active() && $this->impersonation->stillAllowed())) {
            $this->impersonation->stop();

            return $this->leave($request, 'admin/login', 'admin.impersonation.ended');
        }

        if ($customer instanceof Customer && $customer->isBlocked() && ! $this->impersonation->active()) {
            Auth::guard('admin')->logout();
            $request->session()->regenerateToken();

            return $this->leave($request, 'admin/login?status=blocked', 'admin.auth.flash.blocked');
        }

        return $next($request);
    }

    private function leave(Request $request, string $path, string $messageKey): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => __($messageKey)], 401);
        }

        return redirect($path);
    }
}
