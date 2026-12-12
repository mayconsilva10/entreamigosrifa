<?php

namespace Tests\Feature\Platform;

use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\PlatformGatewayAccount;
use App\Services\Gateways\Platform\AsaasPlatformGateway;
use App\Services\Gateways\Platform\MercadoPagoPlatformGateway;
use App\Services\Gateways\Platform\PlatformGateways;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Recebimento da plataforma na gestão (etapa 4 de .claude/gateways-plataforma): cards gerados do registro, conectar
 * conferindo na API (sem nunca devolver a chave), webhook do Asaas criado com token, testar, escolher o ativo com o aviso
 * dos Pix do gateway anterior, desconectar (nunca o ativo), permissão só do Owner e auditoria sem credenciais.
 */
class PlatformGatewaySettingsTest extends TestCase
{
    use RefreshDatabase;

    private const MP_TOKEN = 'APP_USR-TOKEN-SECRETO-9876';

    private const ASAAS_KEY = '$aact_hmlg_CHAVE-SECRETA-4321';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['services.mercadopago.access_token' => '', 'services.mercadopago.webhook_secret' => '']);
    }

    private function asOwner(): PlatformAdmin
    {
        $admin = PlatformAdmin::factory()->create();
        $this->actingAs($admin, 'platform');

        return $admin;
    }

    private function fakeMercadoPagoAccount(int|string $userId = 111, int $status = 200): void
    {
        Http::fake(['api.mercadopago.com/users/me' => Http::response($status === 200 ? ['id' => $userId] : ['message' => 'unauthorized'], $status)]);
    }

    public function test_only_owner_manages_platform_gateways(): void
    {
        PlatformGatewayAccount::factory()->inactive()->create();

        $this->post(route('platform.settings.gateways.connect', ['gateway' => 'mercadopago']), ['access_token' => self::MP_TOKEN])->assertNotFound();

        foreach (['finance', 'support'] as $role) {
            $this->actingAs(PlatformAdmin::factory()->{$role}()->create(), 'platform');

            $this->post(route('platform.settings.gateways.connect', ['gateway' => 'mercadopago']), ['access_token' => self::MP_TOKEN])->assertForbidden();
            $this->post(route('platform.settings.gateways.test', ['gateway' => 'mercadopago']))->assertForbidden();
            $this->post(route('platform.settings.gateways.activate'), ['gateway' => 'mercadopago'])->assertForbidden();
            $this->post(route('platform.settings.gateways.disconnect', ['gateway' => 'mercadopago']))->assertForbidden();
        }

        $this->assertSame(0, PlatformAuditLog::query()->count());
        $this->assertFalse(PlatformGatewayAccount::query()->sole()->is_active);
    }

    public function test_unknown_gateway_is_not_found(): void
    {
        $this->asOwner();

        $this->post(route('platform.settings.gateways.connect', ['gateway' => 'paypal']), ['api_key' => 'x'])->assertNotFound();
        $this->post(route('platform.settings.gateways.activate'), ['gateway' => 'paypal'])->assertNotFound();
    }

    public function test_page_has_one_card_per_registered_gateway_and_shows_the_env_fallback(): void
    {
        config(['services.mercadopago.access_token' => 'ENV-TOKEN']);
        $this->asOwner();

        $response = $this->get(route('platform.settings.index'))->assertOk()
            ->assertSee('Recebimento da plataforma')
            ->assertSee('Mercado Pago configurado no .env (reserva)')
            ->assertSee('Reserva do .env')
            ->assertSee('Não conectado')
            ->assertSee('name="access_token"', false)
            ->assertSee('name="webhook_secret"', false)
            ->assertSee('name="api_key"', false)
            ->assertSee(route('webhooks.gateway.platform', ['gateway' => 'mercadopago']));

        foreach (array_keys(app(PlatformGateways::class)->all()) as $key) {
            $response->assertSee('id="adm-pgw-'.$key.'"', false);
        }

        $response->assertDontSee('adm-pgw-active', false);
    }

    public function test_page_without_any_gateway_warns_that_owners_cannot_pay(): void
    {
        $this->asOwner();

        $this->get(route('platform.settings.index'))->assertOk()
            ->assertSee('os donos não conseguem pagar a liberação');
    }

    public function test_connecting_mercado_pago_checks_the_token_and_never_shows_it_back(): void
    {
        $admin = $this->asOwner();
        $this->fakeMercadoPagoAccount(555);

        $this->post(route('platform.settings.gateways.connect', ['gateway' => 'mercadopago']), [
            'access_token' => self::MP_TOKEN,
            'webhook_secret' => 'segredo-do-webhook-abcd',
        ])->assertRedirect(route('platform.settings.index').'#adm-pgw-mercadopago')
            ->assertSessionHas('toast', ['success', __('platform.settings.gateways.flash.connected')]);

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.mercadopago.com/users/me'
            && $request->hasHeader('Authorization', 'Bearer '.self::MP_TOKEN));

        $account = PlatformGatewayAccount::of('mercadopago');
        $this->assertSame(self::MP_TOKEN, $account->credential('access_token'));
        $this->assertSame('segredo-do-webhook-abcd', $account->credential('webhook_secret'));
        $this->assertSame('555', $account->external_account_id);
        $this->assertFalse($account->is_active);
        $this->assertTrue($account->connectedBy->is($admin));

        $log = PlatformAuditLog::query()->where('action', 'platform_gateway.connected')->sole();
        $this->assertSame('9876', data_get($log->changes, 'after.key_suffix'));
        $this->assertStringNotContainsString(self::MP_TOKEN, (string) json_encode($log->changes));
        $this->assertStringNotContainsString('segredo-do-webhook', (string) json_encode($log->changes));

        $this->get(route('platform.settings.index'))->assertOk()
            ->assertSee('final 9876')
            ->assertSee('Conectado')
            ->assertSee('id="adm-pgw-active"', false)
            ->assertDontSee(self::MP_TOKEN)
            ->assertDontSee('segredo-do-webhook-abcd');
    }

    public function test_rejected_credentials_save_nothing(): void
    {
        $this->asOwner();
        $this->fakeMercadoPagoAccount(status: 401);

        $this->post(route('platform.settings.gateways.connect', ['gateway' => 'mercadopago']), ['access_token' => self::MP_TOKEN])
            ->assertSessionHas('toast', ['danger', __('platform.settings.gateways.flash.rejected')]);

        $this->assertDatabaseCount('platform_gateway_accounts', 0);
        $this->assertSame(1, PlatformAuditLog::query()->where('action', 'platform_gateway.connect_failed')->count());
    }

    public function test_missing_required_credential_calls_no_api(): void
    {
        $this->asOwner();

        $this->post(route('platform.settings.gateways.connect', ['gateway' => 'mercadopago']), ['access_token' => '  ', 'webhook_secret' => 'x'])
            ->assertSessionHas('toast', ['danger', __('platform.settings.gateways.flash.missing')]);

        Http::assertNothingSent();
        $this->assertDatabaseCount('platform_gateway_accounts', 0);
    }

    public function test_blank_optional_credential_keeps_the_saved_one_of_the_same_account(): void
    {
        $this->asOwner();
        PlatformGatewayAccount::factory()->create([
            'credentials' => ['access_token' => 'APP_USR-ANTIGO', 'webhook_secret' => 'segredo-salvo'],
            'external_account_id' => '555',
        ]);
        $this->fakeMercadoPagoAccount(555);

        $this->post(route('platform.settings.gateways.connect', ['gateway' => 'mercadopago']), ['access_token' => self::MP_TOKEN, 'webhook_secret' => ''])
            ->assertSessionHas('toast', ['success', __('platform.settings.gateways.flash.connected')]);

        $account = PlatformGatewayAccount::of('mercadopago');
        $this->assertSame(self::MP_TOKEN, $account->credential('access_token'));
        $this->assertSame('segredo-salvo', $account->credential('webhook_secret'));
        $this->assertTrue($account->is_active);
    }

    public function test_connecting_asaas_creates_the_platform_webhook_with_a_token(): void
    {
        URL::forceRootUrl('https://rifa.test');
        URL::forceScheme('https');
        $this->asOwner();
        Http::fake([
            'api-sandbox.asaas.com/v3/wallets' => Http::response(['data' => [['id' => 'wallet-1']]]),
            'api-sandbox.asaas.com/v3/webhooks?*' => Http::response(['data' => []]),
            'api-sandbox.asaas.com/v3/webhooks' => Http::response(['id' => 'wh-1']),
        ]);

        $this->post(route('platform.settings.gateways.connect', ['gateway' => 'asaas']), ['api_key' => self::ASAAS_KEY])
            ->assertSessionHas('toast', ['success', __('platform.settings.gateways.flash.connected')]);

        $account = PlatformGatewayAccount::of('asaas');
        $this->assertSame(self::ASAAS_KEY, $account->credential('api_key'));
        $this->assertSame('wallet-1', $account->external_account_id);
        $this->assertSame('wh-1', $account->credential('webhook_id'));
        $this->assertSame(64, strlen($account->credential('webhook_token')));

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api-sandbox.asaas.com/v3/webhooks'
            && $request['url'] === 'https://rifa.test/webhooks/asaas/platform'
            && $request['authToken'] === $account->credential('webhook_token')
            && in_array('PAYMENT_RECEIVED', $request['events'], true));

        $this->get(route('platform.settings.index'))->assertOk()
            ->assertSee('Webhook da plataforma configurado')
            ->assertDontSee(self::ASAAS_KEY)
            ->assertDontSee($account->credential('webhook_token'));
    }

    public function test_asaas_key_of_another_account_removes_the_previous_webhook(): void
    {
        URL::forceRootUrl('https://rifa.test');
        URL::forceScheme('https');
        $this->asOwner();
        PlatformGatewayAccount::factory()->asaas()->inactive()->create([
            'credentials' => ['api_key' => '$aact_hmlg_ANTIGA', 'webhook_token' => 'token-antigo', 'webhook_id' => 'wh-antigo'],
            'external_account_id' => 'wallet-antiga',
        ]);
        Http::fake([
            'api-sandbox.asaas.com/v3/wallets' => Http::response(['data' => [['id' => 'wallet-nova']]]),
            'api-sandbox.asaas.com/v3/webhooks/wh-antigo' => Http::response(['deleted' => true]),
            'api-sandbox.asaas.com/v3/webhooks?*' => Http::response(['data' => []]),
            'api-sandbox.asaas.com/v3/webhooks' => Http::response(['id' => 'wh-novo']),
        ]);

        $this->post(route('platform.settings.gateways.connect', ['gateway' => 'asaas']), ['api_key' => self::ASAAS_KEY]);

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/webhooks/wh-antigo')
            && $request->hasHeader('access_token', '$aact_hmlg_ANTIGA'));

        $account = PlatformGatewayAccount::of('asaas');
        $this->assertSame('wallet-nova', $account->external_account_id);
        $this->assertSame('wh-novo', $account->credential('webhook_id'));
        $this->assertNotSame('token-antigo', $account->credential('webhook_token'));
    }

    public function test_asaas_without_https_saves_the_key_and_warns_about_the_webhook(): void
    {
        $this->asOwner();
        Http::fake(['api-sandbox.asaas.com/v3/wallets' => Http::response(['data' => [['id' => 'wallet-1']]])]);

        $this->post(route('platform.settings.gateways.connect', ['gateway' => 'asaas']), ['api_key' => self::ASAAS_KEY])
            ->assertSessionHas('toast', ['success', __('platform.settings.gateways.flash.connected')]);

        $this->assertSame('', PlatformGatewayAccount::of('asaas')->credential('webhook_id'));
        $this->get(route('platform.settings.index'))->assertOk()->assertSee('O site não está em https');
    }

    public function test_switching_the_active_gateway_checks_the_api_and_warns_about_previous_pix(): void
    {
        $this->asOwner();
        PlatformGatewayAccount::factory()->create(['external_account_id' => '111']);
        PlatformGatewayAccount::factory()->asaas()->inactive()->create(['external_account_id' => 'wallet-1']);
        Http::fake(['api-sandbox.asaas.com/v3/wallets' => Http::response(['data' => [['id' => 'wallet-1']]])]);

        $this->get(route('platform.settings.index'))->assertOk()
            ->assertSee('As novas taxas de liberação são cobradas no Mercado Pago.')
            ->assertSee('só liberam a rifa pelo webhook dele');

        $this->post(route('platform.settings.gateways.activate'), ['gateway' => 'asaas'])
            ->assertSessionHas('toast', ['success', __('platform.settings.gateways.flash.switched', ['gateway' => 'Asaas', 'previous' => 'Mercado Pago'])]);

        $this->assertSame('asaas', app(PlatformGateways::class)->active()?->key());
        $this->assertFalse(PlatformGatewayAccount::of('mercadopago')->is_active);

        $log = PlatformAuditLog::query()->where('action', 'platform_gateway.activated')->sole();
        $this->assertSame(['gateway' => 'mercadopago'], $log->changes['before']);
        $this->assertSame(['gateway' => 'asaas'], $log->changes['after']);

        $this->post(route('platform.settings.gateways.activate'), ['gateway' => 'asaas'])
            ->assertSessionHas('toast', ['success', __('platform.settings.gateways.flash.unchanged')]);
    }

    public function test_activation_is_refused_when_the_api_rejects_the_saved_credentials(): void
    {
        $this->asOwner();
        PlatformGatewayAccount::factory()->create();
        PlatformGatewayAccount::factory()->asaas()->inactive()->create();
        Http::fake(['api-sandbox.asaas.com/v3/wallets' => Http::response(['errors' => []], 401)]);

        $this->post(route('platform.settings.gateways.activate'), ['gateway' => 'asaas'])
            ->assertSessionHas('toast', ['danger', __('platform.settings.gateways.flash.activate_failed')]);

        $this->assertSame(MercadoPagoPlatformGateway::KEY, PlatformGatewayAccount::activeAccount()?->gateway);
        $this->assertSame(0, PlatformAuditLog::query()->where('action', 'platform_gateway.activated')->count());
    }

    public function test_testing_the_connection_compares_the_account(): void
    {
        $this->asOwner();
        PlatformGatewayAccount::factory()->create(['external_account_id' => '111']);

        $this->fakeMercadoPagoAccount(111);
        $this->post(route('platform.settings.gateways.test', ['gateway' => 'mercadopago']))
            ->assertSessionHas('toast', ['success', __('platform.settings.gateways.flash.tested')]);

        $this->post(route('platform.settings.gateways.test', ['gateway' => 'asaas']))
            ->assertSessionHas('toast', ['danger', __('platform.settings.gateways.flash.not_connected')]);

        $this->assertSame([true], PlatformAuditLog::query()->where('action', 'platform_gateway.tested')->get()
            ->map(fn (PlatformAuditLog $log) => data_get($log->changes, 'after.ok'))->all());
    }

    public function test_testing_fails_when_the_token_belongs_to_another_account(): void
    {
        $this->asOwner();
        PlatformGatewayAccount::factory()->create(['external_account_id' => '111']);
        $this->fakeMercadoPagoAccount(999);

        $this->post(route('platform.settings.gateways.test', ['gateway' => 'mercadopago']))
            ->assertSessionHas('toast', ['danger', __('platform.settings.gateways.flash.test_failed')]);
    }

    public function test_active_gateway_cannot_be_disconnected(): void
    {
        $this->asOwner();
        PlatformGatewayAccount::factory()->create();

        $this->post(route('platform.settings.gateways.disconnect', ['gateway' => 'mercadopago']))
            ->assertSessionHas('toast', ['danger', __('platform.settings.gateways.flash.disconnect_active')]);

        Http::assertNothingSent();
        $this->assertDatabaseCount('platform_gateway_accounts', 1);
    }

    public function test_disconnecting_asaas_removes_its_webhook_and_credentials(): void
    {
        $this->asOwner();
        PlatformGatewayAccount::factory()->create();
        PlatformGatewayAccount::factory()->asaas()->inactive()->create([
            'credentials' => ['api_key' => self::ASAAS_KEY, 'webhook_token' => 'token', 'webhook_id' => 'wh-1'],
        ]);
        Http::fake(['api-sandbox.asaas.com/v3/webhooks/wh-1' => Http::response(['deleted' => true])]);

        $this->post(route('platform.settings.gateways.disconnect', ['gateway' => 'asaas']))
            ->assertSessionHas('toast', ['success', __('platform.settings.gateways.flash.disconnected')]);

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/webhooks/wh-1'));
        $this->assertNull(PlatformGatewayAccount::of(AsaasPlatformGateway::KEY));

        $log = PlatformAuditLog::query()->where('action', 'platform_gateway.disconnected')->sole();
        $this->assertSame('4321', data_get($log->changes, 'before.key_suffix'));
        $this->assertStringNotContainsString(self::ASAAS_KEY, (string) DB::table('platform_audit_logs')->where('id', $log->id)->value('changes'));
    }
}
