<?php

namespace App\Http\Middleware;

use App\Support\PlatformArea;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * PLATFORM_ALLOWED_IPS preenchido: IP fora da lista recebe 404 (como se a gestão não existisse).
 */
class RestrictPlatformAccessByIp
{
    public function handle(Request $request, Closure $next): Response
    {
        $allowed = PlatformArea::allowedIps();

        if ($allowed !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowed)) {
            abort(404);
        }

        return $next($request);
    }
}
