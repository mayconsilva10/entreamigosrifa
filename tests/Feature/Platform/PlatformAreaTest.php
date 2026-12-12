<?php

namespace Tests\Feature\Platform;

use App\Support\PlatformArea;
use Tests\TestCase;

/**
 * Prefixo da gestão: falha fechada (sem PLATFORM_PATH fora do ambiente local = rotas não registradas).
 */
class PlatformAreaTest extends TestCase
{
    public function test_configured_path_is_used_without_slashes(): void
    {
        config(['rifa.platform_path' => '/g-7f3k9q2m/']);

        $this->assertSame('g-7f3k9q2m', PlatformArea::path());
    }

    public function test_without_path_platform_does_not_exist_outside_local(): void
    {
        config(['rifa.platform_path' => null]);

        $this->app['env'] = 'production';
        $this->assertNull(PlatformArea::path());

        $this->app['env'] = 'local';
        $this->assertSame(PlatformArea::LOCAL_DEFAULT_PATH, PlatformArea::path());
    }

    public function test_allowed_ips_ignore_blanks(): void
    {
        config(['rifa.platform_allowed_ips' => ' 198.51.100.10, ,10.0.0.0/8 ']);

        $this->assertSame(['198.51.100.10', '10.0.0.0/8'], PlatformArea::allowedIps());
    }
}
