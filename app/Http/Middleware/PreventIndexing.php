<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gestão invisível para buscadores: noindex, sem cache e sem Referer (o caminho secreto não vaza em links externos).
 * Respostas 404 saem como o 404 do site, sem estes cabeçalhos: um 404 "diferente" revelaria que o prefixo existe.
 */
class PreventIndexing
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() === Response::HTTP_NOT_FOUND) {
            return $response;
        }

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
