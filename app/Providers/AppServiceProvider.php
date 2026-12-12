<?php

namespace App\Providers;

use App\Enums\PlatformRole;
use App\Models\PlatformAdmin;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Webhook do dono: limite por dono e IP (um dono com muitas vendas não derruba as notificações dos outros)
        RateLimiter::for('gateway-webhook', fn (Request $request) => Limit::perMinute(120)
            ->by('gateway-webhook:'.$request->route()?->parameter('gateway', 'mercadopago').'|'.$request->route()?->originalParameter('owner').'|'.$request->ip()));

        // "Conferir agora" no painel: cada clique é uma consulta à API do Mercado Pago
        RateLimiter::for('mercadopago-check', fn (Request $request) => Limit::perMinute(10)
            ->by('mp-check:'.($request->user('admin')?->getAuthIdentifier() ?? $request->ip())));

        $this->definePlatformGates();
    }

    /**
     * Gates da gestão (platform.*), um por permissão de PlatformRole::abilities().
     * Só um PlatformAdmin ativo passa: dono de rifa (Customer) logado nunca é autorizado.
     */
    private function definePlatformGates(): void
    {
        foreach (array_keys(PlatformRole::abilities()) as $ability) {
            Gate::define($ability, fn (Authenticatable $user): bool => $user instanceof PlatformAdmin && $user->canPerform($ability));
        }
    }
}
