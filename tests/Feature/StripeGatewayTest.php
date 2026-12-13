<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\PaymentGateways;
use App\Services\Gateways\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Stripe do dono (etapa 7 de .claude/gateways): conexão pela chave secreta, endpoint do webhook com segredo, Pix e
 * cartão com a referência np:{id}, e baixa sempre pelo status consultado na API. Só Http::fake, com chaves falsas.
 */
class StripeGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET_KEY = 'sk_test_DONO0FALSO0CHAVE0001';

    private const OTHER_KEY = 'rk_test_OUTRA0CONTA0FALSA0002';

    private const ACCOUNT = 'acct_dono1';

    private const WEBHOOK_SECRET = 'whsec_dono0segredo0falso';

    private const PNG = "\x89PNG\r\n\x1a\nFAKE";

    private const API = 'https://api.stripe.com/v1';

    private const VALID_CPF = '529.982.247-25';

    private Customer $owner;

    private Customer $buyer;

    private Raffle $raffle;

    /** @var array<string, array{0: int, 1: array<string, mixed>|string}|callable> respostas fake por "MÉTODO caminho" */
    private array $routes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutVite();
        config([
            'rifa.checkout_lock_wait_seconds' => 0,
            'rifa.payment_gateways' => [StripeGateway::KEY => StripeGateway::class],
        ]);

        $this->owner = Customer::factory()->create();
        $this->buyer = Customer::factory()->create(['name' => 'Ana Compradora']);
        $this->raffle = Raffle::factory()
            ->withNumbers([3, 7], Raffle::RESERVED, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'share_code' => 'moto']);

        Http::fake(function (Request $request) {
            $path = '/'.ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');
            $route = $this->routes[$request->method().' '.$path] ?? null;

            if (is_callable($route)) {
                $route = $route($request);
            }

            return $route === null
                ? Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing']], 404)
                : Http::response($route[1], $route[0]);
        });
    }

    /**
     * @param  array<string, mixed>|string  $body
     */
    private function fakeRoute(string $route, int $status, array|string $body = []): void
    {
        $this->routes[$route] = [$status, $body];
    }

    private function connectOwner(?string $webhookSecret = self::WEBHOOK_SECRET, ?string $webhookId = 'we_1'): GatewayAccount
    {
        return GatewayAccount::storeApiKey($this->owner, StripeGateway::KEY, self::SECRET_KEY, self::ACCOUNT, array_filter([
            'webhook_secret' => $webhookSecret,
            'webhook_id' => $webhookId,
        ]));
    }

    private function gateway(): StripeGateway
    {
        return new StripeGateway($this->owner);
    }

    /**
     * PaymentIntent do pagamento (pago por padrão, R$ 20,00).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function intent(NumberPayment $payment, array $overrides = []): array
    {
        return array_merge([
            'id' => 'pi_'.$payment->id,
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 2000,
            'amount_received' => 2000,
            'currency' => 'brl',
            'created' => 1_700_000_000,
            'metadata' => ['reference' => $payment->externalReference()],
            'latest_charge' => ['id' => 'ch_1', 'refunded' => false, 'amount_refunded' => 0, 'disputed' => false],
        ], $overrides);
    }

    /**
     * PaymentIntent Pix aguardando pagamento, com o QR em next_action.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function pixIntent(string $id, string $reference, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'object' => 'payment_intent',
            'status' => 'requires_action',
            'amount' => 2000,
            'amount_received' => 0,
            'currency' => 'brl',
            'created' => 1_700_000_000,
            'metadata' => ['reference' => $reference],
            'latest_charge' => null,
            'next_action' => [
                'type' => 'pix_display_qr_code',
                'pix_display_qr_code' => [
                    'data' => 'PIX-STRIPE-DONO',
                    'image_url_png' => 'https://qr.stripe.com/pix_1.png',
                    'expires_at' => time() + 1800,
                ],
            ],
        ], $overrides);
    }

    private function pendingStripePayment(string $method = NumberPayment::METHOD_PIX): NumberPayment
    {
        $payment = NumberPayment::factory()->pending()->create([
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'method' => $method,
            'amount' => 20,
            'numbers' => [3, 7],
            'gateway' => StripeGateway::KEY,
            'gateway_payment_id' => null,
            'gateway_status' => 'requires_action',
            'gateway_collector_id' => self::ACCOUNT,
        ]);

        if ($method === NumberPayment::METHOD_PIX) {
            $payment->forceFill(['gateway_payment_id' => 'pi_'.$payment->id])->save();
        }

        return $payment;
    }

    private function signature(string $payload, string $secret = self::WEBHOOK_SECRET): string
    {
        $timestamp = time();

        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function notify(string $type, array $object, ?string $secret = self::WEBHOOK_SECRET): TestResponse
    {
        $payload = (string) json_encode(['id' => 'evt_1', 'type' => $type, 'data' => ['object' => $object]]);
        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($secret !== null) {
            $server['HTTP_STRIPE_SIGNATURE'] = $this->signature($payload, $secret);
        }

        return $this->call('POST', '/webhooks/stripe/owner/'.$this->owner->id, server: $server, content: $payload);
    }

    private function requestPix(array $body = []): TestResponse
    {
        return $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix', $body);
    }

    private function fakePixCreation(): void
    {
        $this->fakeRoute('GET /v1/payment_intents/search', 200, ['object' => 'search_result', 'data' => []]);
        $this->routes['POST /v1/payment_intents'] = fn (Request $request) => [200, $this->pixIntent('pi_created', (string) $request['metadata']['reference'])];
        $this->fakeRoute('GET /pix_1.png', 200, self::PNG);
    }

    public function test_key_with_unknown_prefix_or_rejected_by_the_api_is_not_saved(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/stripe/key', ['api_key' => 'pk_test_chave_publica'])
            ->assertRedirect('/admin/customer/payment?status=gateway_key_invalid');
        Http::assertNothingSent();

        $this->fakeRoute('GET /v1/account', 401, ['error' => ['type' => 'invalid_request_error', 'code' => 'api_key_expired']]);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/stripe/key', ['api_key' => self::SECRET_KEY])
            ->assertRedirect('/admin/customer/payment?status=gateway_key_invalid');

        $this->assertNull(GatewayAccount::of($this->owner, StripeGateway::KEY));
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/account' && $request->hasHeader('Authorization', 'Bearer '.self::SECRET_KEY));
    }

    public function test_valid_key_on_https_creates_the_webhook_endpoint_and_keeps_its_secret_encrypted(): void
    {
        URL::forceRootUrl('https://rifa.example');
        URL::forceScheme('https');
        $this->fakeRoute('GET /v1/account', 200, ['id' => self::ACCOUNT, 'object' => 'account']);
        $this->fakeRoute('GET /v1/webhook_endpoints', 200, ['data' => [['id' => 'we_old', 'url' => 'https://rifa.example/webhooks/stripe/owner/'.$this->owner->id]]]);
        $this->fakeRoute('DELETE /v1/webhook_endpoints/we_old', 200, ['id' => 'we_old', 'deleted' => true]);
        $this->fakeRoute('POST /v1/webhook_endpoints', 200, ['id' => 'we_new', 'secret' => self::WEBHOOK_SECRET]);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/stripe/key', ['api_key' => self::SECRET_KEY])
            ->assertRedirect('/admin/customer/payment?status=gateway_connected');

        $account = GatewayAccount::of($this->owner, StripeGateway::KEY);
        $this->assertSame(self::ACCOUNT, $account->external_account_id);
        $this->assertTrue($account->is_active);
        $this->assertSame('we_new', $account->credential('webhook_id'));
        $this->assertSame(self::WEBHOOK_SECRET, $account->credential('webhook_secret'));
        $raw = (string) DB::table('gateway_accounts')->value('credentials');
        $this->assertStringNotContainsString(self::SECRET_KEY, $raw);
        $this->assertStringNotContainsString(self::WEBHOOK_SECRET, $raw);

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->url() === self::API.'/webhook_endpoints/we_old');
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::API.'/webhook_endpoints'
            && $request['url'] === 'https://rifa.example/webhooks/stripe/owner/'.$this->owner->id
            && in_array('payment_intent.succeeded', $request['enabled_events'], true)
            && in_array('charge.dispute.created', $request['enabled_events'], true));
        $this->assertSame(self::ACCOUNT, app(PaymentGateways::class)->forOwner($this->owner)?->accountId());
        $this->assertNull($this->gateway()->manualWebhookUrl());
    }

    public function test_reconnecting_the_same_account_updates_the_endpoint_and_keeps_the_secret(): void
    {
        URL::forceRootUrl('https://rifa.example');
        URL::forceScheme('https');
        $this->connectOwner();
        $this->fakeRoute('GET /v1/account', 200, ['id' => self::ACCOUNT]);
        $this->fakeRoute('POST /v1/webhook_endpoints/we_1', 200, ['id' => 'we_1']);

        $this->assertTrue($this->gateway()->connectWithApiKey(self::OTHER_KEY));

        $account = GatewayAccount::of($this->owner, StripeGateway::KEY);
        $this->assertSame(self::OTHER_KEY, $account->credential('api_key'));
        $this->assertSame('we_1', $account->credential('webhook_id'));
        $this->assertSame(self::WEBHOOK_SECRET, $account->credential('webhook_secret'));
        Http::assertNotSent(fn (Request $request) => $request->url() === self::API.'/webhook_endpoints');
    }

    public function test_without_https_the_card_shows_the_url_and_accepts_the_pasted_secret(): void
    {
        $this->fakeRoute('GET /v1/account', 200, ['id' => self::ACCOUNT]);

        $this->assertTrue($this->gateway()->connectWithApiKey(self::SECRET_KEY));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/webhook_endpoints'));

        $url = route('webhooks.gateway.owner', ['gateway' => 'stripe', 'owner' => $this->owner->id]);
        $this->assertSame($url, $this->gateway()->manualWebhookUrl());
        $this->assertFalse($this->gateway()->hasWebhookSecret());

        $this->actingAs($this->owner, 'admin')->get('/admin/customer/payment')
            ->assertOk()
            ->assertSee($url)
            ->assertSee('payment_intent.succeeded')
            ->assertSee('/admin/customer/gateways/stripe/webhook-secret')
            ->assertDontSee(self::SECRET_KEY);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/stripe/webhook-secret', ['webhook_secret' => 'segredo-sem-prefixo'])
            ->assertRedirect('/admin/customer/payment?status=gateway_webhook_invalid');
        $this->assertFalse($this->gateway()->hasWebhookSecret());

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/stripe/webhook-secret', ['webhook_secret' => self::WEBHOOK_SECRET])
            ->assertRedirect('/admin/customer/payment?status=gateway_webhook_saved');

        $account = GatewayAccount::of($this->owner, StripeGateway::KEY);
        $this->assertSame(self::WEBHOOK_SECRET, $account->credential('webhook_secret'));
        $this->assertSame(self::SECRET_KEY, $account->credential('api_key'));
    }

    public function test_pix_creates_a_confirmed_payment_intent_with_the_reference_and_the_reservation_validity(): void
    {
        $this->connectOwner();
        $this->fakePixCreation();

        $this->requestPix()->assertOk()->assertJsonPath('qr_code', 'PIX-STRIPE-DONO')->assertJsonPath('qr_code_base64', base64_encode(self::PNG));

        $payment = NumberPayment::query()->sole();
        $this->assertSame(StripeGateway::KEY, $payment->gateway);
        $this->assertSame('pi_created', $payment->gateway_payment_id);
        $this->assertSame(self::ACCOUNT, $payment->gateway_collector_id);
        $this->assertEqualsWithDelta(time() + 1800, $payment->expires_at->getTimestamp(), 5);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::API.'/payment_intents'
            && $request->isForm()
            && $request->hasHeader('Idempotency-Key')
            && $request['amount'] === 2000
            && $request['currency'] === 'brl'
            && $request['payment_method_types'] === ['pix']
            && $request['payment_method_data'] === ['type' => 'pix']
            && $request['confirm'] === 'true'
            && $request['metadata'] === ['reference' => $payment->externalReference()]
            && $request['payment_method_options']['pix']['expires_after_seconds'] >= 60 * 30
            && $request['payment_method_options']['pix']['expires_after_seconds'] <= 1209600);
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://qr.stripe.com/') && $request->hasHeader('Authorization'));
    }

    public function test_pix_reuses_the_pending_intent_of_the_same_payment_and_cancels_the_expiring_one(): void
    {
        $this->connectOwner();
        $payment = $this->pendingStripePayment();
        $reference = $payment->externalReference();
        $this->fakeRoute('GET /v1/payment_intents/search', 200, ['data' => [
            $this->pixIntent('pi_expiring', $reference, ['created' => 1, 'next_action' => ['type' => 'pix_display_qr_code', 'pix_display_qr_code' => ['data' => 'X', 'expires_at' => time() + 30]]]),
            $this->pixIntent('pi_valid', $reference, ['created' => 2]),
        ]]);
        $this->fakeRoute('POST /v1/payment_intents/pi_expiring/cancel', 200, $this->pixIntent('pi_expiring', $reference, ['status' => 'canceled']));
        $this->fakeRoute('GET /pix_1.png', 200, self::PNG);

        $pix = $this->gateway()->createPix($payment, $this->raffle, $this->buyer);

        $this->assertSame('pi_valid', $pix?->id);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/payment_intents/pi_expiring/cancel');
        Http::assertNotSent(fn (Request $request) => $request->url() === self::API.'/payment_intents');
    }

    public function test_pix_below_the_minimum_or_with_api_failure_is_not_created(): void
    {
        $this->connectOwner();
        $this->raffle->update(['number_price' => 0.2]);

        $this->requestPix()->assertStatus(502);
        Http::assertNothingSent();

        $this->raffle->update(['number_price' => 10]);
        $this->fakeRoute('GET /v1/payment_intents/search', 500, ['error' => ['type' => 'api_error']]);

        $this->requestPix()->assertStatus(502);
        $this->assertSame(0, NumberPayment::query()->count());
        Http::assertNotSent(fn (Request $request) => $request->url() === self::API.'/payment_intents');
    }

    public function test_pix_refused_for_missing_tax_id_starts_asking_the_buyer_cpf(): void
    {
        $this->connectOwner();
        $this->fakeRoute('GET /v1/payment_intents/search', 200, ['data' => []]);
        $this->fakeRoute('POST /v1/payment_intents', 400, ['error' => ['type' => 'invalid_request_error', 'code' => 'parameter_missing', 'param' => 'payment_method_data[billing_details][tax_id]']]);

        $this->assertFalse($this->gateway()->requiresBuyerDocument($this->buyer));
        $this->requestPix()->assertStatus(502);
        $this->assertTrue($this->gateway()->requiresBuyerDocument($this->buyer));

        $this->requestPix()->assertStatus(422)->assertJsonPath('code', 'document_required');

        $this->fakePixCreation();
        $this->requestPix(['document' => self::VALID_CPF])->assertOk();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::API.'/payment_intents'
            && ($request['payment_method_data']['billing_details']['tax_id'] ?? null) === '52998224725');
        $this->assertStringNotContainsString('52998224725', (string) json_encode(NumberPayment::query()->sole()->getAttributes()));
    }

    public function test_card_creates_a_checkout_session_with_the_reference_on_the_payment_intent(): void
    {
        $this->connectOwner();
        $this->fakeRoute('POST /v1/checkout/sessions', 200, ['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']);

        $this->actingAs($this->buyer, 'website')->get('/getMercadoPagoCheckOut/moto')
            ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');

        $payment = NumberPayment::query()->sole();
        $this->assertSame(NumberPayment::METHOD_CHECKOUT_PRO, $payment->method);
        $this->assertSame('cs_test_1', $payment->gateway_reference_id);

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/checkout/sessions'
            && $request->hasHeader('Idempotency-Key', 'np-checkout-'.$payment->id)
            && $request['mode'] === 'payment'
            && $request['payment_method_types'] === ['card']
            && $request['line_items'][0]['price_data']['unit_amount'] === 2000
            && $request['line_items'][0]['price_data']['currency'] === 'brl'
            && $request['metadata'] === ['reference' => $payment->externalReference()]
            && $request['payment_intent_data']['metadata'] === ['reference' => $payment->externalReference()]
            && str_contains($request['success_url'], 'payment_id={CHECKOUT_SESSION_ID}')
            && $request['expires_at'] >= time() + 1800
            && $request['expires_at'] <= time() + 86400);
    }

    public function test_card_return_with_the_session_id_confirms_in_the_api_and_expires_the_session(): void
    {
        $this->connectOwner();
        $payment = $this->pendingStripePayment(NumberPayment::METHOD_CHECKOUT_PRO);
        $payment->forceFill(['gateway_reference_id' => 'cs_test_1'])->save();
        $this->fakeRoute('GET /v1/checkout/sessions/cs_test_1', 200, ['id' => 'cs_test_1', 'status' => 'complete', 'payment_intent' => 'pi_'.$payment->id]);
        $this->fakeRoute('GET /v1/payment_intents/pi_'.$payment->id, 200, $this->intent($payment));
        $this->fakeRoute('GET /v1/payment_intents/search', 200, ['data' => [$this->intent($payment)]]);
        $this->fakeRoute('POST /v1/checkout/sessions/cs_test_1/expire', 400, ['error' => ['type' => 'invalid_request_error']]);

        $this->actingAs($this->buyer, 'website')
            ->get('/checkoutFinish/moto?number_payment='.$payment->id.'&status_sys=mp_success&payment_id=cs_test_1')
            ->assertRedirect('/checkoutFinish/moto?type_payment=mp');

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->status);
        $this->assertSame('pi_'.$payment->id, $payment->gateway_payment_id);
        $this->assertNotNull($payment->preference_expired_at);
        $this->assertSame([3, 7], $this->raffle->numbersOfCustomer($this->buyer->id)['paid']);
    }

    public function test_fetch_search_and_cancel_translate_status_and_separate_failure_from_not_found(): void
    {
        $this->connectOwner();
        $payment = $this->pendingStripePayment();
        $reference = $payment->externalReference();
        $this->fakeRoute('GET /v1/payment_intents/pi_refunded', 200, $this->intent($payment, ['id' => 'pi_refunded', 'latest_charge' => ['refunded' => false, 'amount_refunded' => 500]]));
        $this->fakeRoute('GET /v1/payment_intents/pi_disputed', 200, $this->intent($payment, ['id' => 'pi_disputed', 'latest_charge' => ['disputed' => true]]));
        $this->fakeRoute('GET /v1/payment_intents/pi_expired', 200, $this->intent($payment, ['id' => 'pi_expired', 'status' => 'requires_payment_method', 'last_payment_error' => ['code' => 'payment_intent_payment_attempt_expired']]));
        $this->fakeRoute('GET /v1/payment_intents/pi_down', 500, ['error' => ['type' => 'api_error']]);
        $this->fakeRoute('GET /v1/payment_intents/search', 200, ['data' => [
            $this->intent($payment, ['id' => 'pi_paid_no_charge', 'created' => 2, 'latest_charge' => 'ch_1']),
            $this->pixIntent('pi_pending', $reference, ['created' => 1]),
        ]]);
        $this->fakeRoute('GET /v1/payment_intents/pi_paid_no_charge', 200, $this->intent($payment, ['id' => 'pi_paid_no_charge', 'latest_charge' => ['refunded' => true, 'amount_refunded' => 2000]]));
        $this->fakeRoute('POST /v1/payment_intents/pi_pending/cancel', 200, $this->pixIntent('pi_pending', $reference, ['status' => 'canceled', 'cancellation_reason' => 'requested_by_customer']));
        $this->fakeRoute('POST /v1/payment_intents/pi_paid/cancel', 400, ['error' => ['type' => 'invalid_request_error', 'code' => 'payment_intent_unexpected_state']]);
        $gateway = $this->gateway();

        $this->assertSame(GatewayPaymentStatus::Refunded, $gateway->fetchPayment('pi_refunded')?->status);
        $this->assertSame(GatewayPaymentStatus::ChargedBack, $gateway->fetchPayment('pi_disputed')?->status);
        $expired = $gateway->fetchPayment('pi_expired');
        $this->assertSame(GatewayPaymentStatus::Rejected, $expired?->status);
        $this->assertTrue($expired->expired);
        $this->assertSame(self::ACCOUNT, $expired->collectorId);

        $this->assertNull($gateway->fetchPayment('pi_missing'));
        $this->assertFalse($gateway->lastCallFailed());
        $this->assertNull($gateway->fetchPayment('pi_down'));
        $this->assertTrue($gateway->lastCallFailed());

        $attempts = $gateway->searchByReference($reference);
        $this->assertSame(['pi_paid_no_charge', 'pi_pending'], array_map(fn ($attempt) => $attempt->id, $attempts));
        $this->assertSame(GatewayPaymentStatus::Refunded, $attempts[0]->status);
        $this->assertSame('pi_paid_no_charge', $gateway->findByReference($reference)?->id);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), self::API.'/payment_intents/search')
            && $request['query'] === "metadata['reference']:'".$reference."'"
            && $request['expand'] === ['data.latest_charge']);

        $this->assertSame(GatewayPaymentStatus::Cancelled, $gateway->cancelPayment('pi_pending')?->status);
        $this->assertNull($gateway->cancelPayment('pi_paid'));

        $this->fakeRoute('GET /v1/payment_intents/search', 500, ['error' => ['type' => 'api_error']]);
        $this->assertNull($gateway->searchByReference($reference));
        $this->assertTrue($gateway->lastCallFailed());
    }

    public function test_status_mapping_raw_statuses_and_expire_checkout(): void
    {
        $this->assertSame(GatewayPaymentStatus::Approved, StripeGateway::mapStatus('succeeded'));
        $this->assertSame(GatewayPaymentStatus::InReview, StripeGateway::mapStatus('processing'));
        $this->assertSame(GatewayPaymentStatus::Pending, StripeGateway::mapStatus('requires_action'));
        $this->assertSame(GatewayPaymentStatus::Pending, StripeGateway::mapStatus('desconhecido'));
        $this->assertSame(['refunded'], StripeGateway::rawStatusesFor(GatewayPaymentStatus::Refunded));
        $this->assertSame(['disputed'], StripeGateway::rawStatusesFor(GatewayPaymentStatus::ChargedBack));

        $this->connectOwner();
        $this->fakeRoute('POST /v1/checkout/sessions/cs_open/expire', 200, ['id' => 'cs_open', 'status' => 'expired']);
        $this->fakeRoute('POST /v1/checkout/sessions/cs_down/expire', 500, ['error' => ['type' => 'api_error']]);
        $this->fakeRoute('GET /v1/checkout/sessions/cs_down', 500, ['error' => ['type' => 'api_error']]);
        $gateway = $this->gateway();

        $this->assertTrue($gateway->supportsCheckout());
        $this->assertTrue($gateway->expireCheckout('cs_open'));
        $this->assertFalse($gateway->expireCheckout('cs_down'));
        $this->assertFalse($gateway->expireCheckout('pref-do-mercado-pago'));
    }

    public function test_webhook_with_valid_signature_approves_with_the_status_read_from_the_api(): void
    {
        $this->connectOwner();
        $payment = $this->pendingStripePayment();
        $this->fakeRoute('GET /v1/payment_intents/pi_'.$payment->id, 200, $this->intent($payment));

        $this->notify('payment_intent.succeeded', ['id' => 'pi_'.$payment->id, 'object' => 'payment_intent', 'status' => 'succeeded'])->assertOk();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->status);
        $this->assertSame('succeeded', $payment->gateway_status);
        $this->assertSame([3, 7], $this->raffle->numbersOfCustomer($this->buyer->id)['paid']);
    }

    public function test_webhook_with_invalid_or_missing_signature_is_refused_without_consulting(): void
    {
        $this->connectOwner();
        $payment = $this->pendingStripePayment();
        $object = ['id' => 'pi_'.$payment->id, 'object' => 'payment_intent', 'status' => 'succeeded'];

        $this->notify('payment_intent.succeeded', $object, 'whsec_outro')->assertStatus(401);
        $this->notify('payment_intent.succeeded', $object, null)->assertStatus(401);

        $this->connectOwner(null);
        $this->notify('payment_intent.succeeded', $object)->assertStatus(401);

        Http::assertNothingSent();
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->refresh()->status);
    }

    public function test_body_status_is_ignored_and_pending_in_the_api_does_not_approve(): void
    {
        $this->connectOwner();
        $payment = $this->pendingStripePayment();
        $this->fakeRoute('GET /v1/payment_intents/pi_'.$payment->id, 200, $this->pixIntent('pi_'.$payment->id, $payment->externalReference()));

        $this->notify('payment_intent.succeeded', ['id' => 'pi_'.$payment->id, 'object' => 'payment_intent', 'status' => 'succeeded'])->assertOk();

        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->refresh()->status);
        $this->assertSame([], $this->raffle->numbersOfCustomer($this->buyer->id)['paid']);
    }

    public function test_refund_and_dispute_after_approval_are_read_from_the_charge(): void
    {
        $this->connectOwner();
        $payment = $this->pendingStripePayment();
        $path = 'GET /v1/payment_intents/pi_'.$payment->id;
        $this->fakeRoute($path, 200, $this->intent($payment));
        $this->notify('payment_intent.succeeded', ['id' => 'pi_'.$payment->id, 'object' => 'payment_intent'])->assertOk();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->refresh()->status);

        $this->fakeRoute($path, 200, $this->intent($payment, ['latest_charge' => ['id' => 'ch_1', 'refunded' => true, 'amount_refunded' => 2000]]));
        $this->notify('charge.refunded', ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_'.$payment->id])->assertOk();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_REFUNDED, $payment->status);
        $this->assertSame('refunded', $payment->gateway_status);

        $other = $this->pendingStripePayment();
        $this->fakeRoute('GET /v1/payment_intents/pi_'.$other->id, 200, $this->intent($other));
        $this->notify('payment_intent.succeeded', ['id' => 'pi_'.$other->id, 'object' => 'payment_intent'])->assertOk();
        $this->fakeRoute('GET /v1/payment_intents/pi_'.$other->id, 200, $this->intent($other, ['latest_charge' => ['id' => 'ch_2', 'disputed' => true]]));
        $this->notify('charge.dispute.created', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_'.$other->id])->assertOk();

        $this->assertSame('disputed', $other->refresh()->gateway_status);
        $this->assertSame(GatewayPaymentStatus::ChargedBack, $other->gatewayStatus());
    }

    public function test_api_failure_on_webhook_answers_503_and_revoked_key_flags_the_account(): void
    {
        $this->connectOwner();
        $payment = $this->pendingStripePayment();
        $object = ['id' => 'pi_'.$payment->id, 'object' => 'payment_intent'];

        $this->fakeRoute('GET /v1/payment_intents/pi_'.$payment->id, 500, ['error' => ['type' => 'api_error']]);
        $this->notify('payment_intent.succeeded', $object)->assertStatus(503);
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->refresh()->status);
        $this->assertNull(GatewayAccount::of($this->owner, StripeGateway::KEY)->token_error_at);

        $this->fakeRoute('GET /v1/payment_intents/pi_'.$payment->id, 401, ['error' => ['type' => 'invalid_request_error']]);
        $this->notify('payment_intent.succeeded', $object)->assertStatus(503);
        $this->assertNotNull(GatewayAccount::of($this->owner, StripeGateway::KEY)->token_error_at);
    }

    public function test_disconnect_removes_the_webhook_endpoint_and_the_credentials(): void
    {
        $this->connectOwner();
        $this->fakeRoute('DELETE /v1/webhook_endpoints/we_1', 200, ['id' => 'we_1', 'deleted' => true]);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/stripe/disconnect')
            ->assertRedirect('/admin/customer/payment?status=gateway_disconnected');

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->url() === self::API.'/webhook_endpoints/we_1');
        $account = GatewayAccount::of($this->owner, StripeGateway::KEY);
        $this->assertFalse($account->hasCredentials());
        $this->assertSame('', $account->credential('webhook_secret'));
    }
}
