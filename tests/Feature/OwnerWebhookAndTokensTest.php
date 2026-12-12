<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\NumberPayment;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Webhook do dono (reenvio em falha da API, assinatura, janela do ts, throttle), tokens recusados
 * e a conta Mercado Pago do dono (desconectar com pendentes, trocar de conta).
 */
class OwnerWebhookAndTokensTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    private Customer $buyer;

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutVite();
        config(['services.mercadopago.client_id' => 'APP-1', 'services.mercadopago.client_secret' => 'SECRET']);

        $this->owner = Customer::factory()->withMercadoPago(['access_token' => 'OWNER-TOKEN', 'refresh_token' => 'TG-OLD'])->create();
        $this->buyer = Customer::factory()->create();
        $this->raffle = Raffle::factory()
            ->withNumbers([3, 7], Raffle::RESERVED, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'share_code' => 'moto']);
    }

    private function pendingPayment(array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->create($attributes + [
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => '555',
            'gateway_collector_id' => '123',
        ]);
    }

    /** @return array<string, mixed> */
    private function apiPayment(NumberPayment $payment, string $status = 'approved'): array
    {
        return ['id' => 555, 'status' => $status, 'external_reference' => 'np:'.$payment->id, 'transaction_amount' => 20, 'currency_id' => 'BRL', 'collector_id' => 123];
    }

    private function notify(?Customer $owner = null, array $headers = []): TestResponse
    {
        return $this->withHeaders($headers)->postJson(
            '/webhooks/mercadopago/owner/'.($owner ?? $this->owner)->id.'?data.id=555&type=payment',
            ['type' => 'payment', 'data' => ['id' => '555']],
        );
    }

    /** @return array<string, string> */
    private function signedHeaders(string $ts, string $secret = 'segredo'): array
    {
        return [
            'x-signature' => 'ts='.$ts.',v1='.hash_hmac('sha256', 'id:555;request-id:req-1;ts:'.$ts.';', $secret),
            'x-request-id' => 'req-1',
        ];
    }

    public function test_webhook_answers_5xx_when_the_api_fails_so_mercado_pago_retries(): void
    {
        $payment = $this->pendingPayment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::sequence()
            ->push(['message' => 'internal'], 500)
            ->push($this->apiPayment($payment))]);

        $this->notify()->assertStatus(503);
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);

        $this->notify()->assertOk();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
    }

    public function test_webhook_answers_200_for_notifications_that_are_not_ours_or_already_processed(): void
    {
        // Já processado: aprovado, números confirmados como pagos
        $payment = $this->pendingPayment([
            'status' => NumberPayment::STATUS_APPROVED,
            'gateway_status' => 'approved',
            'paid_at' => now()->subHour(),
        ]);
        $this->raffle->takenNumbers()->update(['situation' => Raffle::UNAVAILABLE]);
        $before = $payment->fresh()->only(['status', 'gateway_status', 'gateway_status_detail', 'paid_at', 'updated_at', 'issue', 'issue_numbers', 'numbers']);
        $numbersBefore = $this->raffle->takenNumbers()->orderBy('number')->get(['number', 'situation', 'customer_id'])->toArray();

        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::sequence()
            ->push(['message' => 'not found'], 404)
            ->push(['id' => 555, 'status' => 'approved', 'external_reference' => 'pedido-de-outro-sistema'])
            ->push($this->apiPayment($payment))]);

        $this->travel(5)->minutes();

        $this->notify()->assertOk();
        $this->notify()->assertOk();
        $this->notify()->assertOk();
        $this->postJson('/webhooks/mercadopago/owner/'.$this->owner->id, ['type' => 'merchant_order', 'data' => ['id' => '9']])->assertOk();

        $after = $payment->fresh()->only(['status', 'gateway_status', 'gateway_status_detail', 'paid_at', 'updated_at', 'issue', 'issue_numbers', 'numbers']);
        $this->assertEquals($before, $after);
        $this->assertSame(
            $numbersBefore,
            $this->raffle->takenNumbers()->orderBy('number')->get(['number', 'situation', 'customer_id'])->toArray(),
        );
        $this->assertSame(1, NumberPayment::query()->count());
        Http::assertSentCount(3);
    }

    public function test_webhook_with_rejected_token_flags_the_owner_and_asks_for_a_retry(): void
    {
        $this->pendingPayment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response(['message' => 'unauthorized'], 401)]);

        $this->notify()->assertStatus(503);

        $this->assertTrue($this->owner->fresh()->hasMercadoPagoTokenError());
    }

    public function test_signature_is_required_and_must_be_recent_when_the_secret_is_configured(): void
    {
        config(['services.mercadopago.webhook_secret' => 'segredo']);
        $payment = $this->pendingPayment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->apiPayment($payment))]);

        $this->notify()->assertUnauthorized();
        $this->notify(headers: $this->signedHeaders((string) now()->subMinutes(11)->getTimestamp()))->assertUnauthorized();
        $this->notify(headers: $this->signedHeaders((string) now()->addMinutes(11)->getTimestamp()))->assertUnauthorized();
        $this->notify(headers: $this->signedHeaders((string) now()->getTimestamp(), 'outro'))->assertUnauthorized();
        Http::assertNothingSent();
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);

        // ts em milissegundos também é aceito
        $this->notify(headers: $this->signedHeaders((string) now()->getTimestampMs()))->assertOk();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
    }

    public function test_owner_with_manual_token_does_not_need_a_signature(): void
    {
        config(['services.mercadopago.webhook_secret' => 'segredo']);
        $manual = Customer::factory()->withMercadoPago(['manual_access_token' => 'MANUAL'], [])->create();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response(['message' => 'not found'], 404)]);

        $this->notify($manual)->assertOk();

        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer MANUAL'));
    }

    public function test_webhook_is_throttled_per_owner(): void
    {
        $other = Customer::factory()->withMercadoPago(['access_token' => 'OTHER'], [])->create();

        for ($i = 0; $i < 120; $i++) {
            $this->postJson('/webhooks/mercadopago/owner/'.$this->owner->id, ['type' => 'merchant_order'])->assertOk();
        }

        $this->postJson('/webhooks/mercadopago/owner/'.$this->owner->id, ['type' => 'merchant_order'])->assertStatus(429);
        $this->postJson('/webhooks/mercadopago/owner/'.$other->id, ['type' => 'merchant_order'])->assertOk();
    }

    public function test_refresh_rejected_with_invalid_grant_flags_the_owner_without_stopping_the_others(): void
    {
        GatewayAccount::saveMercadoPago($this->owner, [], ['token_expires_at' => now()->addDays(5)]);
        $healthy = Customer::factory()->withMercadoPago(['access_token' => 'OLD', 'refresh_token' => 'TG-OK'], ['token_expires_at' => now()->addDays(5)])->create();
        Http::fake(['api.mercadopago.com/oauth/token' => fn (HttpRequest $request) => $request['refresh_token'] === 'TG-OLD'
            ? Http::response(['error' => 'invalid_grant', 'message' => 'invalid refresh_token'], 400)
            : Http::response(['access_token' => 'NEW', 'refresh_token' => 'TG-NEW', 'expires_in' => 15552000])]);

        $this->artisan('mercadopago:refresh-tokens')->assertFailed();

        $this->assertTrue($this->owner->fresh()->hasMercadoPagoTokenError());
        $this->assertSame('OWNER-TOKEN', $this->owner->fresh()->mercadoPagoToken());
        $this->assertSame('NEW', $healthy->fresh()->mercadoPagoToken());
        $this->assertFalse($healthy->fresh()->hasMercadoPagoTokenError());

        $this->actingAs($this->owner->fresh(), 'admin')
            ->get('/admin/customer/payment')
            ->assertOk()
            ->assertSee('O Mercado Pago recusou o acesso à sua conta');
    }

    public function test_pix_with_rejected_owner_token_returns_a_friendly_502_and_warns_the_owner(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments' => Http::response(['message' => 'invalid access token', 'status' => 401], 401)]);

        $this->actingAs($this->buyer, 'website')
            ->postJson('/checkout/moto/pix')
            ->assertStatus(502)
            ->assertExactJson(['message' => __('raffle.pix_unavailable')]);

        $this->assertDatabaseCount('number_payments', 0);
        $this->assertTrue($this->owner->fresh()->hasMercadoPagoTokenError());
    }

    public function test_reconnecting_clears_the_token_error(): void
    {
        $this->owner->markMercadoPagoTokenError();
        Http::fake(['api.mercadopago.com/oauth/token' => Http::response(['access_token' => 'APP_USR-NEW', 'refresh_token' => 'TG-NEW', 'user_id' => 123, 'expires_in' => 15552000])]);

        $this->actingAs($this->owner, 'admin')
            ->withSession(['mp_oauth_state' => 'certo'])
            ->get('/admin/customer/mercadopago/callback?code=abc&state=certo')
            ->assertRedirect('/admin/customer/payment?status=mp_connected');

        $this->assertFalse($this->owner->fresh()->hasMercadoPagoTokenError());
        $this->assertSame('APP_USR-NEW', $this->owner->fresh()->mercadoPagoToken());
    }

    public function test_disconnect_syncs_pending_payments_and_asks_for_confirmation_while_one_can_still_be_paid(): void
    {
        $payment = $this->pendingPayment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->apiPayment($payment, 'pending'))]);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/mercadopago/disconnect')
            ->assertRedirect('/admin/customer/payment?status=mp_disconnect_pending');
        $this->assertTrue($this->owner->fresh()->hasMercadoPagoConnected());

        $this->actingAs($this->owner->fresh(), 'admin')
            ->get('/admin/customer/payment?status=mp_disconnect_pending')
            ->assertSee('form="mp-disconnect-confirm"', false)
            ->assertSee('Desconectar mesmo assim');

        $this->actingAs($this->owner->fresh(), 'admin')
            ->post('/admin/customer/mercadopago/disconnect', ['confirm' => '1'])
            ->assertRedirect('/admin/customer/payment?status=mp_disconnected');
        $this->assertFalse($this->owner->fresh()->hasMercadoPagoConnected());
    }

    public function test_disconnect_applies_a_payment_already_approved_and_disconnects_directly(): void
    {
        $payment = $this->pendingPayment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->apiPayment($payment))]);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/mercadopago/disconnect')
            ->assertRedirect('/admin/customer/payment?status=mp_disconnected');

        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
        $this->assertFalse($this->owner->fresh()->hasMercadoPagoConnected());
        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer OWNER-TOKEN'));
    }

    public function test_reconnecting_with_another_account_syncs_with_the_old_token_and_warns_about_pending_payments(): void
    {
        $payment = $this->pendingPayment();
        Http::fake([
            'api.mercadopago.com/oauth/token' => Http::response(['access_token' => 'APP_USR-OTHER', 'refresh_token' => 'TG-OTHER', 'user_id' => 999, 'expires_in' => 15552000]),
            'api.mercadopago.com/v1/payments/555' => Http::response($this->apiPayment($payment, 'pending')),
        ]);

        $this->actingAs($this->owner, 'admin')
            ->withSession(['mp_oauth_state' => 'certo'])
            ->get('/admin/customer/mercadopago/callback?code=abc&state=certo')
            ->assertRedirect('/admin/customer/payment?status=mp_connected_other_account');

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/v1/payments/555')
            && $request->hasHeader('Authorization', 'Bearer OWNER-TOKEN'));
        $owner = $this->owner->fresh();
        $this->assertSame('999', $owner->mercadoPagoAccountId());
        $this->assertSame('APP_USR-OTHER', $owner->mercadoPagoToken());
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);
    }
}
