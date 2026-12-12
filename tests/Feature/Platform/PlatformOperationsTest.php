<?php

namespace Tests\Feature\Platform;

use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Services\Platform\PlatformOperations;
use App\Support\Heartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Operação (saúde do sistema): só Owner, heartbeat atrasado vira alerta, botões chamam os comandos e auditam,
 * failed_jobs reenviar/apagar, credenciais só sim/não, debug em produção e log de erros mascarado.
 */
class PlatformOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'services.mercadopago.access_token' => 'APP_USR-1234567890-segredo-da-plataforma',
            'services.mercadopago.public_key' => 'APP_USR-chave-publica-1234',
            'services.mercadopago.client_id' => '',
            'services.mercadopago.client_secret' => '',
            'services.mercadopago.webhook_secret' => 'webhook-segredo-xyz',
        ]);
    }

    private function asRole(string $role = 'owner'): static
    {
        $factory = PlatformAdmin::factory();
        $admin = match ($role) {
            'finance' => $factory->finance()->create(),
            'support' => $factory->support()->create(),
            default => $factory->create(),
        };

        return $this->actingAs($admin, 'platform');
    }

    private function failJob(string $uuid, string $exception = 'RuntimeException: falhou'): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid,
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SendReceipt', 'data' => ['email' => 'comprador@exemplo.com']]),
            'exception' => $exception."\n#0 stack trace",
            'failed_at' => now(),
        ]);
    }

    public function test_only_owner_sees_and_runs_operations(): void
    {
        $this->get(route('platform.operations.index'))->assertNotFound();
        $this->post(route('platform.operations.run', 'sync-pending'))->assertNotFound();

        foreach (['finance', 'support'] as $role) {
            $this->asRole($role)->get(route('platform.operations.index'))->assertForbidden();
            $this->post(route('platform.operations.run', 'sync-pending'))->assertForbidden();
            $this->post(route('platform.operations.failed-jobs.retry', (string) Str::uuid()))->assertForbidden();
            $this->post(route('platform.operations.failed-jobs.destroy', (string) Str::uuid()))->assertForbidden();
        }

        $this->assertSame(0, PlatformAuditLog::query()->count());

        $response = $this->asRole()->get(route('platform.operations.index'))->assertOk();
        $response->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        $response->assertSee(route('platform.operations.index'), false);
    }

    public function test_late_or_missing_heartbeat_raises_alert(): void
    {
        $this->travelTo(now()->startOfMinute());
        Heartbeat::beat('mercadopago:refresh-tokens');

        $this->asRole()->get(route('platform.operations.index'))
            ->assertOk()
            ->assertSee('Sincronização de pagamentos pendentes · atrasado')
            ->assertSee('nunca executado')
            ->assertSee('Renovação dos tokens do Mercado Pago · em dia')
            ->assertSee('Liberação de reservas vencidas · atrasado')
            ->assertSee(route('platform.operations.run', 'release-reservations'), false);

        Heartbeat::beat('payments:sync-pending');
        $this->travel(11)->minutes();

        $heartbeats = app(PlatformOperations::class)->heartbeats();
        $this->assertTrue($heartbeats['sync-pending']['late']);
        $this->assertFalse($heartbeats['refresh-tokens']['late']);

        $this->travelBack();
        $this->travelTo(now()->startOfMinute()->addMinutes(9));
        $this->assertFalse(app(PlatformOperations::class)->heartbeats()['sync-pending']['late']);
    }

    public function test_scheduled_commands_write_heartbeat(): void
    {
        $this->assertNull(Heartbeat::last('payments:sync-pending'));
        $this->assertNull(Heartbeat::last('mercadopago:refresh-tokens'));

        $this->artisan('payments:sync-pending')->assertSuccessful();
        $this->artisan('mercadopago:refresh-tokens')->assertSuccessful();
        $this->artisan('raffles:release-expired-reservations')->assertSuccessful();

        $this->assertNotNull(Heartbeat::last('payments:sync-pending'));
        $this->assertNotNull(Heartbeat::last('mercadopago:refresh-tokens'));
        $heartbeats = app(PlatformOperations::class)->heartbeats();
        $this->assertFalse($heartbeats['sync-pending']['late']);
        $this->assertFalse($heartbeats['release-reservations']['late']);
    }

    public function test_run_buttons_call_commands_and_are_audited(): void
    {
        Artisan::shouldReceive('call')->once()->with('payments:sync-pending', [], Mockery::any())->andReturn(0);
        Artisan::shouldReceive('call')->once()->with('mercadopago:refresh-tokens', [], Mockery::any())->andReturn(1);
        Artisan::shouldReceive('call')->once()->with('raffles:release-expired-reservations', [], Mockery::any())->andReturn(0);

        $this->asRole()->post(route('platform.operations.run', 'sync-pending'))
            ->assertRedirect(route('platform.operations.index'))
            ->assertSessionHas('toast', fn (array $toast) => $toast[0] === 'success');

        $this->post(route('platform.operations.run', 'refresh-tokens'))
            ->assertRedirect(route('platform.operations.index'))
            ->assertSessionHas('toast', fn (array $toast) => $toast[0] === 'danger');

        $this->post(route('platform.operations.run', 'release-reservations'))
            ->assertRedirect(route('platform.operations.index'))
            ->assertSessionHas('toast', fn (array $toast) => $toast[0] === 'success');

        $this->post(route('platform.operations.run', 'migrate'))->assertNotFound();

        $logs = PlatformAuditLog::query()->where('action', 'operations.command_run')->orderBy('id')->get();
        $this->assertCount(3, $logs);
        $this->assertSame(['command' => 'payments:sync-pending', 'exit_code' => 0], $logs[0]->changes['after']);
        $this->assertSame(1, $logs[1]->changes['after']['exit_code']);
        $this->assertSame(['command' => 'raffles:release-expired-reservations', 'exit_code' => 0], $logs[2]->changes['after']);
    }

    public function test_run_is_skipped_while_another_run_holds_the_lock(): void
    {
        Artisan::shouldReceive('call')->never();
        $lock = cache()->lock('platform.operations.run.sync-pending', 60);
        $lock->get();

        $this->asRole()->post(route('platform.operations.run', 'sync-pending'))
            ->assertSessionHas('toast', fn (array $toast) => $toast[0] === 'danger' && str_contains($toast[1], 'já está rodando'));

        $lock->release();
        $this->assertSame(0, PlatformAuditLog::query()->count());
    }

    public function test_failed_jobs_are_listed_without_payload_and_can_be_retried_or_deleted(): void
    {
        $retry = (string) Str::uuid();
        $forget = (string) Str::uuid();
        $this->failJob($retry, 'Exception: falhou para ana.souza@gmail.com');
        $this->failJob($forget);

        $this->asRole()->get(route('platform.operations.index'))
            ->assertOk()
            ->assertSee('2 jobs com falha na fila')
            ->assertSee('SendReceipt')
            ->assertSee('an***@gmail.com')
            ->assertDontSee('ana.souza@gmail.com')
            ->assertDontSee('comprador@exemplo.com')
            ->assertDontSee('stack trace')
            ->assertSee(route('platform.operations.failed-jobs.retry', $retry), false);

        $this->post(route('platform.operations.failed-jobs.destroy', $forget))
            ->assertSessionHas('toast', fn (array $toast) => $toast[0] === 'success');
        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $forget]);

        Artisan::shouldReceive('call')->once()->with('queue:retry', ['id' => [$retry]], Mockery::any())->andReturn(0);
        $this->post(route('platform.operations.failed-jobs.retry', $retry))
            ->assertSessionHas('toast', fn (array $toast) => $toast[0] === 'success');

        $this->post(route('platform.operations.failed-jobs.retry', (string) Str::uuid()))->assertNotFound();

        $this->assertSame(1, PlatformAuditLog::query()->where('action', 'operations.failed_job_deleted')->count());
        $retried = PlatformAuditLog::query()->where('action', 'operations.failed_job_retried')->sole();
        $this->assertSame(['job_id' => $retry, 'job' => 'SendReceipt', 'exit_code' => 0], $retried->changes['after']);
    }

    public function test_credentials_show_only_yes_or_no_and_debug_in_production_alerts(): void
    {
        $response = $this->asRole()->get(route('platform.operations.index'))->assertOk();
        $response->assertSee('Credenciais do Mercado Pago da plataforma configuradas')
            ->assertSee('OAuth dos donos: não')
            ->assertDontSee('APP_USR-1234567890')
            ->assertDontSee('segredo-da-plataforma')
            ->assertDontSee('webhook-segredo-xyz')
            ->assertDontSee('Modo debug ligado em produção');

        config(['services.mercadopago.access_token' => null, 'app.debug' => true]);
        $this->app['env'] = 'production';

        $checks = app(PlatformOperations::class)->checks();
        $this->assertFalse($checks['mp_platform']);
        $this->assertTrue($checks['debug_in_production']);

        $this->get(route('platform.operations.index'))
            ->assertSee('Credenciais do Mercado Pago da plataforma não configuradas')
            ->assertSee('Modo debug ligado em produção');
    }

    public function test_log_shows_only_errors_with_secrets_masked(): void
    {
        $path = storage_path('framework/testing/operations-'.Str::random(8).'.log');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, implode("\n", [
            '[2026-11-29 10:00:00] testing.INFO: Pagamento aprovado {"email":"info@exemplo.com"}',
            '[2026-11-29 10:01:00] testing.ERROR: Falha no Mercado Pago access_token=APP_USR-998877665544-abcdef para maria.lima@gmail.com {"owner":5}',
            '#0 /var/www/app/Services/MercadoPago.php(10): segredo-na-stack',
            '[2026-11-29 10:02:00] testing.CRITICAL: Bearer abc.def.ghi recusado; "refresh_token":"TG-123456-abcdef" cpf 123.456.789-09 tel 18991234115',
            '[2026-11-29 10:03:00] testing.WARNING: Token Mercado Pago do dono não renovado',
            '',
        ]));

        try {
            $entries = app(PlatformOperations::class)->recentErrors($path);
        } finally {
            @unlink($path);
        }

        $this->assertCount(2, $entries);
        $this->assertSame('CRITICAL', $entries[0]['level']);
        $this->assertSame('ERROR', $entries[1]['level']);

        $all = $entries[0]['message'].' '.$entries[1]['message'];
        foreach (['APP_USR-998877665544', 'maria.lima@gmail.com', 'abc.def.ghi', 'TG-123456-abcdef', '123.456.789-09', '18991234115', 'segredo-na-stack', 'info@exemplo.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $all, $secret);
        }
        $this->assertStringContainsString('ma***@gmail.com', $all);
        $this->assertStringContainsString('Bearer ***', $all);
        $this->assertStringContainsString('****4115', $all);
        $this->assertStringContainsString('Falha no Mercado Pago', $all);
    }

    public function test_mask_hides_tokens_and_keeps_regular_text(): void
    {
        $this->assertSame('Pix não gerado (code: 0)', PlatformOperations::mask('Pix não gerado (code: 0)'));
        $this->assertSame('password=***', PlatformOperations::mask('password=hunter2'));
        $this->assertSame('APP_USR-***', PlatformOperations::mask('APP_USR-1234567890-abcdef'));
        $this->assertSame('id *** ok', PlatformOperations::mask('id '.str_repeat('a1B2', 10).' ok'));
    }
}
