<?php

namespace Tests\Feature\Platform;

use App\Http\Middleware\EnsurePlatformAdminIsActive;
use App\Http\Middleware\PreventIndexing;
use App\Http\Middleware\RestrictPlatformAccessByIp;
use App\Support\PlatformArea;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Checklist de segurança da gestão varrendo Route::getRoutes(): toda rota platform.* com PreventIndexing e lista de IPs,
 * todas (exceto login e definição de senha) com a autenticação da gestão e "can:platform.*", e o prefixo secreto
 * fora do JS, das traduções e dos templates do site e do /admin.
 */
class PlatformRouteSecurityTest extends TestCase
{
    /** Rotas abertas a visitantes (o restante da gestão responde 404 sem login). */
    private const PUBLIC_ROUTES = ['platform.login', 'platform.login.attempt', 'platform.password.setup', 'platform.password.setup.store'];

    /** Rotas autenticadas que todo usuário ativo da gestão pode usar, sem Gate. */
    private const WITHOUT_GATE = ['platform.logout'];

    /**
     * @return array<string, RoutingRoute>
     */
    private function platformRoutes(): array
    {
        $routes = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            if (str_starts_with($name, 'platform.')) {
                $routes[$name] = $route;
            }
        }

        $this->assertNotEmpty($routes, 'As rotas da gestão precisam estar registradas nos testes.');

        return $routes;
    }

    public function test_every_platform_route_is_hidden_from_indexing_and_ip_restricted(): void
    {
        foreach ($this->platformRoutes() as $name => $route) {
            $middleware = $route->gatherMiddleware();

            $this->assertContains(PreventIndexing::class, $middleware, $name);
            $this->assertContains(RestrictPlatformAccessByIp::class, $middleware, $name);
            $this->assertStringStartsWith((string) PlatformArea::path(), $route->uri(), $name);
        }
    }

    public function test_every_non_public_route_requires_platform_login_and_a_gate(): void
    {
        foreach ($this->platformRoutes() as $name => $route) {
            if (in_array($name, self::PUBLIC_ROUTES, true)) {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            $this->assertContains(EnsurePlatformAdminIsActive::class, $middleware, $name);

            if (in_array($name, self::WITHOUT_GATE, true)) {
                continue;
            }

            $gates = array_filter($middleware, fn ($item): bool => is_string($item) && str_starts_with($item, 'can:platform.'));
            $this->assertNotEmpty($gates, "{$name} precisa de can:platform.*");
        }
    }

    public function test_public_routes_that_check_credentials_or_tokens_are_throttled(): void
    {
        foreach ($this->platformRoutes() as $name => $route) {
            if (! in_array($name, self::PUBLIC_ROUTES, true) || $name === 'platform.login') {
                continue;
            }

            $throttled = array_filter($route->gatherMiddleware(), fn ($item): bool => is_string($item) && str_starts_with($item, 'throttle:'));
            $this->assertNotEmpty($throttled, "{$name} precisa de throttle");
        }
    }

    public function test_secret_path_is_absent_from_public_sources(): void
    {
        $needles = array_unique([(string) PlatformArea::path(), '/'.PlatformArea::LOCAL_DEFAULT_PATH, "'".PlatformArea::LOCAL_DEFAULT_PATH."'"]);
        $sources = [
            resource_path('js'),
            lang_path(),
            resource_path('templates/default/admin'),
            resource_path('templates/default/website'),
            public_path('themes'),
            public_path('robots.txt'),
        ];

        $found = [];
        foreach ($sources as $source) {
            $files = is_dir($source) ? File::allFiles($source) : [new \SplFileInfo($source)];
            foreach ($files as $file) {
                $contents = File::get($file->getPathname());
                foreach ($needles as $needle) {
                    if (Str::contains($contents, $needle)) {
                        $found[] = $needle.' em '.str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
                    }
                }
            }
        }

        $this->assertSame([], $found);
    }
}
