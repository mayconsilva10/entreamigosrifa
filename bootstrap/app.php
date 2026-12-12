<?php

use App\Http\Middleware\PreventIndexing;
use App\Http\Middleware\RestrictPlatformAccessByIp;
use App\Http\Middleware\SetLocale;
use App\Support\PlatformArea;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Gestão da plataforma: só existe com prefixo configurado (falha fechada fora do ambiente local)
            $platformPath = PlatformArea::path();
            if ($platformPath === null) {
                return;
            }

            Route::middleware(['web', PreventIndexing::class, RestrictPlatformAccessByIp::class])
                ->prefix($platformPath)
                ->name('platform.')
                ->group(base_path('routes/platform.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Visitante sem login: painel vai para /admin/login, site vai para a home.
        // A gestão da plataforma não entra aqui: visitante recebe 404 (EnsurePlatformAdminIsActive), nunca redirect.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('admin*') ? '/admin/login' : '/');
        $middleware->redirectUsersTo('/admin');

        // Chamadas externas (Mercado Pago, Google Identity, clientes da API JWT)
        $middleware->validateCsrfTokens(except: [
            'admin/payments/notificationMp',
            'webhooks/*/owner/*',
            'webhooks/*/platform',
            'admin/login-google',
            'api/v1/auth',
        ]);

        // Cookie criado pelo script do Google (não é criptografado pelo Laravel)
        $middleware->encryptCookies(except: ['g_csrf_token']);

        // Idioma da requisição (?lang, cookie, cadastro, navegador)
        $middleware->web(append: [SetLocale::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
