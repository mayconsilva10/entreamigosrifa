<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\Gateways\PaymentGateways;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Conexão simplificada do Mercado Pago: o dono cola o Access Token no card (sem OAuth configurado na plataforma).
 */
class MercadoPagoTokenConnectTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutVite();
        config(['services.mercadopago.client_id' => null, 'services.mercadopago.client_secret' => null]);
        $this->owner = Customer::factory()->create();
    }

    public function test_card_shows_the_token_form_with_steps_when_oauth_is_not_configured(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->get('/admin/customer/payment')
            ->assertOk()
            ->assertSee('action="/admin/customer/mercadopago/token"', false)
            ->assertSee('developers/panel/app', false)
            ->assertSee('Credenciais de produção')
            ->assertDontSee('name="public_key"', false);
    }

    public function test_valid_token_is_checked_and_connects_the_owner(): void
    {
        Http::fake(['api.mercadopago.com/users/me' => Http::response(['id' => 987654])]);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/mercadopago/token', ['access_token' => ' APP_USR-NOVO '])
            ->assertRedirect('/admin/customer/payment?status=mp_token_connected');

        $owner = $this->owner->fresh();
        $this->assertSame('APP_USR-NOVO', $owner->mercadoPagoToken());
        $this->assertSame('987654', $owner->mercadoPagoAccountId());
        $this->assertInstanceOf(MercadoPagoGateway::class, (new PaymentGateways)->forOwner($owner));
        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer APP_USR-NOVO'));

        $this->actingAs($owner, 'admin')
            ->get('/admin/customer/payment')
            ->assertSee('conta 987654')
            ->assertDontSee('APP_USR-NOVO');
    }

    public function test_rejected_token_is_not_saved(): void
    {
        Http::fake(['api.mercadopago.com/users/me' => Http::response(['message' => 'invalid'], 401)]);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/mercadopago/token', ['access_token' => 'APP_USR-RUIM'])
            ->assertRedirect('/admin/customer/payment?status=mp_token_invalid');

        $this->assertSame('', $this->owner->fresh()->mercadoPagoToken());
    }

    public function test_empty_token_is_refused_without_calling_the_api(): void
    {
        Http::fake();

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/mercadopago/token', ['access_token' => '   '])
            ->assertRedirect('/admin/customer/payment?status=mp_token_invalid');

        Http::assertNothingSent();
    }

    public function test_disconnect_removes_the_pasted_token(): void
    {
        Http::fake(['api.mercadopago.com/users/me' => Http::response(['id' => 1])]);
        $this->actingAs($this->owner, 'admin')->post('/admin/customer/mercadopago/token', ['access_token' => 'APP_USR-X']);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/mercadopago/disconnect')
            ->assertRedirect('/admin/customer/payment?status=mp_disconnected');

        $owner = $this->owner->fresh();
        $this->assertSame('', $owner->mercadoPagoToken());
        $this->assertNull($owner->mercadoPagoAccountId());
    }

    public function test_saving_the_pix_form_keeps_the_mercado_pago_token(): void
    {
        Http::fake(['api.mercadopago.com/users/me' => Http::response(['id' => 1])]);
        $this->actingAs($this->owner, 'admin')->post('/admin/customer/mercadopago/token', ['access_token' => 'APP_USR-X']);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/setPayments', ['type_key' => 'email', 'pix_key' => 'dono@example.com'])
            ->assertRedirect('/admin/customer/payment?status=payments_updated');

        $this->assertSame('APP_USR-X', $this->owner->fresh()->mercadoPagoToken());
    }
}
