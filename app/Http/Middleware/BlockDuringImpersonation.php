<?php

namespace App\Http\Middleware;

use App\Services\Platform\CustomerImpersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rotas do /admin que mexem com dinheiro ou com a senha do dono: recusadas enquanto a gestão está "vendo como" o dono.
 */
class BlockDuringImpersonation
{
    public function __construct(private CustomerImpersonation $impersonation) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->impersonation->active()) {
            return $next($request);
        }

        $message = __('admin.impersonation.blocked_action');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return redirect()->back(fallback: '/admin')->with('toast', ['danger', $message]);
    }
}
