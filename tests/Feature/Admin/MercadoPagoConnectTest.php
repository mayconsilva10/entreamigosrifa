<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Conexão da conta Mercado Pago do dono por OAuth (Configurações > Pagamentos) e renovação dos tokens.
 */
class MercadoPagoConnectTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutVite();
        config(['services.mercadopago.client_id' => 'APP-1', 'services.mercadopago.client_secret' => 'SECRET']);
        $this->owner = Customer::factory()->create();
    }

    public function test_payment_settings_offer_the_connect_button(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->get('/admin/customer/payment')
            ->assertOk()
            ->assertSee('Conectar Mercado Pago')
            ->assertSee('href="'.route('admin.mercadopago.connect').'"', false);
    }

    public function test_connect_redirects_to_mercado_pago_with_state(): void
    {
        $response = $this->actingAs($this->owner, 'admin')->get('/admin/customer/mercadopago/connect');

        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://auth.mercadopago.com.br/authorization?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('APP-1', $query['client_id']);
        $this->assertSame(route('admin.mercadopago.callback'), $query['redirect_uri']);
        $this->assertSame(session('mp_oauth_state'), $query['state']);
    }

    public function test_callback_rejects_a_wrong_state(): void
    {
        Http::fake();

        $this->actingAs($this->owner, 'admin')
            ->withSession(['mp_oauth_state' => 'certo'])
            ->get('/admin/customer/mercadopago/callback?code=abc&state=errado')
            ->assertRedirect('/admin/customer/payment?status=mp_connect_failed');

        Http::assertNothingSent();
        $this->assertFalse($this->owner->fresh()->hasMercadoPagoConnected());
    }

    public function test_callback_stores_encrypted_tokens_and_disconnect_removes_them(): void
    {
        Http::fake(['api.mercadopago.com/oauth/token' => Http::response([
            'access_token' => 'APP_USR-OWNER',
            'refresh_token' => 'TG-REFRESH',
            'public_key' => 'APP_USR-PUBLIC',
            'user_id' => 987,
            'expires_in' => 15552000,
        ])]);

        $this->actingAs($this->owner, 'admin')
            ->withSession(['mp_oauth_state' => 'certo'])
            ->get('/admin/customer/mercadopago/callback?code=abc&state=certo')
            ->assertRedirect('/admin/customer/payment?status=mp_connected');

        Http::assertSent(fn (HttpRequest $request) => $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'abc'
            && $request['client_secret'] === 'SECRET');

        $owner = $this->owner->fresh();
        $this->assertSame('APP_USR-OWNER', $owner->mercadoPagoToken());
        $this->assertSame('987', $owner->mercadoPagoAccountId());
        $this->assertStringNotContainsString('APP_USR-OWNER', (string) DB::table('gateway_accounts')->where('customer_id', $owner->id)->value('credentials'));

        $this->actingAs($owner, 'admin')
            ->get('/admin/customer/payment')
            ->assertSee('Conta conectada')
            ->assertSee('Desconectar');

        $this->actingAs($owner, 'admin')
            ->post('/admin/customer/mercadopago/disconnect')
            ->assertRedirect('/admin/customer/payment?status=mp_disconnected');
        $this->assertSame('', $owner->fresh()->mercadoPagoToken());
    }

    public function test_refresh_command_renews_tokens_close_to_expiring(): void
    {
        $expiring = Customer::factory()->withMercadoPago(['access_token' => 'OLD', 'refresh_token' => 'TG-1'], ['token_expires_at' => now()->addDays(5)])->create();
        $fresh = Customer::factory()->withMercadoPago(['access_token' => 'KEEP', 'refresh_token' => 'TG-2'], ['token_expires_at' => now()->addDays(150)])->create();
        Http::fake(['api.mercadopago.com/oauth/token' => Http::response(['access_token' => 'NEW', 'refresh_token' => 'TG-3', 'expires_in' => 15552000])]);

        $this->artisan('mercadopago:refresh-tokens')->assertSuccessful();

        $this->assertSame('NEW', $expiring->fresh()->mercadoPagoToken());
        $this->assertSame('TG-3', $expiring->fresh()->mercadoPagoAccount->credential('refresh_token'));
        $this->assertSame('KEEP', $fresh->fresh()->mercadoPagoToken());
        Http::assertSentCount(1);
    }
}
