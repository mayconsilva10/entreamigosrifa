<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\PlatformAdmin;
use App\Models\PlatformGatewayAccount;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\InvalidWebhookSignatureException;
use App\Services\Gateways\Platform\PlatformGateways;
use App\Services\Gateways\Platform\StripePlatformGateway;
use App\Services\Gateways\StripeApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Stripe da plataforma (etapa 6 de .claude/gateways-plataforma): Pix por PaymentIntent confirmado no servidor, cartão por
 * Checkout Session, consulta/busca por metadata, estorno, webhook com Stripe-Signature e a liberação da rifa. Só
 * Http::fake, com credenciais falsas.
 */
class StripePlatformGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET_KEY = 'sk_test_PLATAFORMA0FALSA0CHAVE1234';

    private const WEBHOOK_SECRET = 'whsec_segredo0falso';

    private const PNG = "\x89PNG\r\n\x1a\nFAKE";

    private const API = 'https://api.stripe.com/v1';

    private Customer $owner;

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config([
            'services.mercadopago.access_token' => '',
            'services.mercadopago.webhook_secret' => '',
            'rifa.price_per_number' => 0.10,
            'rifa.release_fee_minimum' => 5.00,
            'rifa.release_fee_cap_percent' => 5,
        ]);

        $this->owner = Customer::factory()->create(['name' => 'Ana Lima']);
        $this->raffle = Raffle::factory()->awaitingPayment()->create([
            'customer_id' => $this->owner->id,
            'total_numbers' => 1000,
            'number_price' => 10,
            'currency' => 'BRL',
        ]);
    }

    private function stripe(): StripePlatformGateway
    {
        return new StripePlatformGateway(self::SECRET_KEY, self::WEBHOOK_SECRET);
    }

    private function activateStripe(): void
    {
        PlatformGatewayAccount::factory()->stripe()->create([
            'credentials' => ['secret_key' => self::SECRET_KEY, 'webhook_secret' => self::WEBHOOK_SECRET],
        ]);
    }

    /**
     * PaymentIntent pago que cobre a taxa (R$ 100,00) da rifa.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function intent(array $overrides = []): array
    {
        return array_merge([
            'id' => 'pi_1',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 10000,
            'amount_received' => 10000,
            'currency' => 'brl',
            'created' => 1_700_000_000,
            'metadata' => ['reference' => 'rl:'.$this->raffle->id],
            'latest_charge' => ['id' => 'ch_1', 'refunded' => false, 'amount_refunded' => 0, 'disputed' => false],
        ], $overrides);
    }

    /**
     * PaymentIntent Pix aguardando pagamento, com o QR em next_action.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function pixIntent(array $overrides = []): array
    {
        return array_merge($this->intent([
            'id' => 'pi_pix',
            'status' => 'requires_action',
            'amount_received' => 0,
            'latest_charge' => null,
            'next_action' => [
                'type' => 'pix_display_qr_code',
                'pix_display_qr_code' => [
                    'data' => 'PIX-STRIPE-COPIA-E-COLA',
                    'image_url_png' => 'https://qr.stripe.com/pix_1.png',
                    'expires_at' => time() + 3600,
                ],
            ],
        ]), $overrides);
    }

    private function signature(string $payload, ?int $timestamp = null, string $secret = self::WEBHOOK_SECRET): string
    {
        $timestamp ??= time();

        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function webhookRequest(string $type, array $object, ?string $signature = null): Request
    {
        $payload = (string) json_encode(['id' => 'evt_1', 'type' => $type, 'data' => ['object' => $object]]);

        return Request::create('/webhooks/stripe/platform', 'POST', server: [
            'HTTP_STRIPE_SIGNATURE' => $signature ?? $this->signature($payload),
            'CONTENT_TYPE' => 'application/json',
        ], content: $payload);
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function postWebhook(string $type, array $object, ?string $signature = null): TestResponse
    {
        $payload = (string) json_encode(['id' => 'evt_1', 'type' => $type, 'data' => ['object' => $object]]);

        return $this->call('POST', '/webhooks/stripe/platform', server: [
            'HTTP_STRIPE_SIGNATURE' => $signature ?? $this->signature($payload),
            'CONTENT_TYPE' => 'application/json',
        ], content: $payload);
    }

    public function test_registry_has_stripe_and_saved_account_configures_it(): void
    {
        $gateways = new PlatformGateways;

        $this->assertFalse($gateways->get('stripe')->isConfigured());
        $this->assertFalse((new StripePlatformGateway('pk_test_123'))->isConfigured());

        $this->activateStripe();
        $active = $gateways->active();

        $this->assertInstanceOf(StripePlatformGateway::class, $active);
        $this->assertTrue($active->supportsCheckout());
        $this->assertFalse($active->requiresPayerDocument($this->raffle));
        $this->assertSame(0.5, $active->minimumAmount());
        $this->assertSame(['secret_key' => true, 'webhook_secret' => false], StripePlatformGateway::credentialFields());
        $this->assertFalse(StripePlatformGateway::managesWebhook());
    }

    public function test_pix_creates_a_confirmed_payment_intent_with_the_reference_and_downloads_the_qr(): void
    {
        Http::fake([
            'api.stripe.com/v1/payment_intents/search*' => Http::response(['data' => []]),
            'api.stripe.com/v1/payment_intents' => Http::response($this->pixIntent()),
            'qr.stripe.com/*' => Http::response(self::PNG, 200, ['Content-Type' => 'image/png']),
        ]);

        $pix = $this->stripe()->createReleasePix($this->raffle, 100.0);

        $this->assertNotNull($pix);
        $this->assertSame('pi_pix', $pix->id);
        $this->assertSame(GatewayPaymentStatus::Pending, $pix->status);
        $this->assertSame('PIX-STRIPE-COPIA-E-COLA', $pix->qrCode);
        $this->assertSame(base64_encode(self::PNG), $pix->qrCodeBase64);
        $this->assertNotNull($pix->expiresAt);

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === self::API.'/payment_intents'
            && $request->method() === 'POST'
            && $request->isForm()
            && $request->hasHeader('Authorization', 'Bearer '.self::SECRET_KEY)
            && $request->hasHeader('Idempotency-Key')
            && $request['amount'] === 10000
            && $request['currency'] === 'brl'
            && $request['payment_method_types'] === ['pix']
            && $request['payment_method_data'] === ['type' => 'pix']
            && $request['confirm'] === 'true'
            && $request['metadata'] === ['reference' => 'rl:'.$this->raffle->id]);
        Http::assertNotSent(fn (HttpRequest $request): bool => str_starts_with($request->url(), 'https://qr.stripe.com/') && $request->hasHeader('Authorization'));
        Http::assertSent(fn (HttpRequest $request): bool => str_starts_with($request->url(), self::API.'/payment_intents/search')
            && $request['query'] === "metadata['reference']:'rl:".$this->raffle->id."'");
    }

    public function test_pix_reuses_the_pending_intent_with_the_same_value_and_cancels_the_others(): void
    {
        Http::fake([
            'api.stripe.com/v1/payment_intents/search*' => Http::response(['data' => [
                $this->pixIntent(['id' => 'pi_old', 'amount' => 12000, 'created' => 1]),
                $this->pixIntent(['id' => 'pi_same', 'created' => 2]),
            ]]),
            'api.stripe.com/v1/payment_intents/pi_old/cancel' => Http::response($this->pixIntent(['id' => 'pi_old', 'status' => 'canceled'])),
            'qr.stripe.com/*' => Http::response('nao-e-png', 200),
        ]);

        $pix = $this->stripe()->createReleasePix($this->raffle, 100.0);

        $this->assertSame('pi_same', $pix?->id);
        $this->assertSame('', $pix->qrCodeBase64);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === self::API.'/payment_intents/pi_old/cancel');
        Http::assertNotSent(fn (HttpRequest $request): bool => $request->url() === self::API.'/payment_intents');
    }

    public function test_pix_is_not_created_below_the_minimum_without_key_or_when_the_search_fails(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['type' => 'api_error']], 500)]);

        $this->assertNull($this->stripe()->createReleasePix($this->raffle, 0.49));
        $this->assertNull((new StripePlatformGateway)->createReleasePix($this->raffle, 100.0));
        Http::assertNothingSent();

        $stripe = $this->stripe();
        $this->assertNull($stripe->createReleasePix($this->raffle, 100.0));
        $this->assertTrue($stripe->lastCallFailed());
        Http::assertNotSent(fn (HttpRequest $request): bool => $request->url() === self::API.'/payment_intents');
    }

    public function test_checkout_session_charges_the_fee_in_cents_with_the_reference_on_the_payment_intent(): void
    {
        Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1'])]);

        $link = $this->stripe()->createReleaseCheckout($this->raffle, 100.0, 'https://rifa.test/admin/'.$this->raffle->id.'/checkout/return');

        $this->assertSame('cs_test_1', $link?->id);
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_1', $link->url);
        Http::assertSent(fn (HttpRequest $request): bool => $request->isForm()
            && $request['mode'] === 'payment'
            && $request['payment_method_types'] === ['card']
            && $request['line_items'][0]['quantity'] === 1
            && $request['line_items'][0]['price_data']['currency'] === 'brl'
            && $request['line_items'][0]['price_data']['unit_amount'] === 10000
            && $request['success_url'] === 'https://rifa.test/admin/'.$this->raffle->id.'/checkout/return?payment_id={CHECKOUT_SESSION_ID}'
            && $request['metadata'] === ['reference' => 'rl:'.$this->raffle->id]
            && $request['payment_intent_data']['metadata'] === ['reference' => 'rl:'.$this->raffle->id]);
    }

    public function test_fetch_translates_status_refund_and_dispute_and_separates_failure_from_not_found(): void
    {
        Http::fake([
            'api.stripe.com/v1/payment_intents/pi_ok*' => Http::response($this->intent(['id' => 'pi_ok'])),
            'api.stripe.com/v1/payment_intents/pi_refunded*' => Http::response($this->intent(['id' => 'pi_refunded', 'latest_charge' => ['refunded' => true, 'amount_refunded' => 10000]])),
            'api.stripe.com/v1/payment_intents/pi_disputed*' => Http::response($this->intent(['id' => 'pi_disputed', 'latest_charge' => ['disputed' => true]])),
            'api.stripe.com/v1/payment_intents/pi_processing*' => Http::response($this->intent(['id' => 'pi_processing', 'status' => 'processing'])),
            'api.stripe.com/v1/payment_intents/pi_missing*' => Http::response(['error' => ['code' => 'resource_missing']], 404),
            'api.stripe.com/v1/payment_intents/pi_down*' => Http::response(['error' => ['type' => 'api_error']], 500),
        ]);
        $stripe = $this->stripe();

        $payment = $stripe->fetchPayment('pi_ok');
        $this->assertSame(GatewayPaymentStatus::Approved, $payment?->status);
        $this->assertSame(100.0, $payment->amount);
        $this->assertSame('BRL', $payment->currency);
        $this->assertSame('rl:'.$this->raffle->id, $payment->externalReference);

        $this->assertSame(GatewayPaymentStatus::Refunded, $stripe->fetchPayment('pi_refunded')?->status);
        $this->assertSame(GatewayPaymentStatus::ChargedBack, $stripe->fetchPayment('pi_disputed')?->status);
        $this->assertSame(GatewayPaymentStatus::InReview, $stripe->fetchPayment('pi_processing')?->status);

        $this->assertNull($stripe->fetchPayment('pi_missing'));
        $this->assertFalse($stripe->lastCallFailed());

        $this->assertNull($stripe->fetchPayment('pi_down'));
        $this->assertTrue($stripe->lastCallFailed());

        Http::assertSent(fn (HttpRequest $request): bool => str_starts_with($request->url(), self::API.'/payment_intents/pi_ok')
            && $request['expand'] === ['latest_charge']);
    }

    public function test_fetch_resolves_the_checkout_session_to_its_payment_intent(): void
    {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_test_1' => Http::response(['id' => 'cs_test_1', 'payment_intent' => 'pi_1']),
            'api.stripe.com/v1/checkout/sessions/cs_test_open' => Http::response(['id' => 'cs_test_open', 'payment_intent' => null]),
            'api.stripe.com/v1/payment_intents/pi_1*' => Http::response($this->intent()),
        ]);
        $stripe = $this->stripe();

        $this->assertSame('pi_1', $stripe->fetchPayment('cs_test_1')?->id);
        $this->assertNull($stripe->fetchPayment('cs_test_open'));
        $this->assertFalse($stripe->lastCallFailed());
    }

    public function test_finds_the_approved_payment_that_covers_the_fee_by_metadata(): void
    {
        Http::fake([
            'api.stripe.com/v1/payment_intents/search*' => Http::response(['data' => [
                $this->intent(['id' => 'pi_low', 'amount' => 5000, 'amount_received' => 5000, 'created' => 3]),
                $this->intent(['id' => 'pi_usd', 'currency' => 'usd', 'created' => 2]),
                $this->intent(['id' => 'pi_other', 'metadata' => ['reference' => 'rl:999']]),
                $this->intent(['id' => 'pi_1', 'created' => 1]),
            ]]),
            'api.stripe.com/v1/payment_intents/pi_low*' => Http::response($this->intent(['id' => 'pi_low', 'amount' => 5000, 'amount_received' => 5000])),
            'api.stripe.com/v1/payment_intents/pi_usd*' => Http::response($this->intent(['id' => 'pi_usd', 'currency' => 'usd'])),
            'api.stripe.com/v1/payment_intents/pi_1*' => Http::response($this->intent()),
        ]);

        $this->assertSame('pi_1', $this->stripe()->findApprovedByReference($this->raffle)?->id);
        Http::assertNotSent(fn (HttpRequest $request): bool => str_starts_with($request->url(), self::API.'/payment_intents/pi_other'));
    }

    public function test_search_failure_and_refunded_payment_are_not_an_approval(): void
    {
        Http::fake([
            'api.stripe.com/v1/payment_intents/search*' => Http::sequence()
                ->push(['error' => ['type' => 'api_error']], 500)
                ->push(['data' => [$this->intent()]]),
            'api.stripe.com/v1/payment_intents/pi_1*' => Http::response($this->intent(['latest_charge' => ['refunded' => true, 'amount_refunded' => 10000]])),
        ]);
        $stripe = $this->stripe();

        $this->assertNull($stripe->findApprovedByReference($this->raffle));
        $this->assertTrue($stripe->lastCallFailed());

        $this->assertNull($stripe->findApprovedByReference($this->raffle));
        $this->assertFalse($stripe->lastCallFailed());
    }

    public function test_refund_posts_the_whole_payment_intent_once_and_returns_it_refunded(): void
    {
        Http::fake([
            'api.stripe.com/v1/refunds' => Http::response(['id' => 're_1', 'status' => 'pending']),
            'api.stripe.com/v1/payment_intents/pi_1*' => Http::response($this->intent()),
        ]);

        $refunded = $this->stripe()->refund('pi_1');

        $this->assertSame(GatewayPaymentStatus::Refunded, $refunded?->status);
        $this->assertSame('pi_1', $refunded->id);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === self::API.'/refunds'
            && $request['payment_intent'] === 'pi_1'
            && $request->hasHeader('Idempotency-Key', 'refund-pi_1'));
    }

    public function test_refund_refused_by_the_api_returns_null(): void
    {
        Http::fake(['api.stripe.com/v1/refunds' => Http::response(['error' => ['code' => 'charge_already_refunded']], 400)]);
        $stripe = $this->stripe();

        $this->assertNull($stripe->refund('pi_1'));
        $this->assertTrue($stripe->lastCallFailed());
    }

    public function test_webhook_signature_is_required_and_the_payment_intent_id_comes_from_the_event(): void
    {
        $stripe = $this->stripe();

        $this->assertSame('pi_1', $stripe->parseWebhook($this->webhookRequest('payment_intent.succeeded', ['object' => 'payment_intent', 'id' => 'pi_1'])));
        $this->assertSame('pi_2', $stripe->parseWebhook($this->webhookRequest('charge.refunded', ['object' => 'charge', 'id' => 'ch_1', 'payment_intent' => 'pi_2'])));
        $this->assertSame('pi_3', $stripe->parseWebhook($this->webhookRequest('charge.dispute.created', ['object' => 'dispute', 'id' => 'dp_1', 'payment_intent' => 'pi_3'])));
        $this->assertNull($stripe->parseWebhook($this->webhookRequest('customer.created', ['object' => 'customer', 'id' => 'cus_1'])));

        $invalid = [
            't='.time().',v1='.str_repeat('0', 64),
            $this->signature('{"outro":"corpo"}'),
            'v1=sem-carimbo',
            '',
        ];
        foreach ($invalid as $signature) {
            try {
                $stripe->parseWebhook($this->webhookRequest('payment_intent.succeeded', ['object' => 'payment_intent', 'id' => 'pi_1'], $signature));
                $this->fail('Assinatura inválida aceita: '.$signature);
            } catch (InvalidWebhookSignatureException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidWebhookSignatureException::class);
        (new StripePlatformGateway(self::SECRET_KEY))->parseWebhook($this->webhookRequest('payment_intent.succeeded', ['object' => 'payment_intent', 'id' => 'pi_1']));
    }

    public function test_signature_outside_the_tolerance_is_refused(): void
    {
        $payload = '{"type":"payment_intent.succeeded"}';
        $now = 1_800_000_000;

        $this->assertTrue(StripeApi::hasValidSignature($payload, $this->signature($payload, $now - 300), self::WEBHOOK_SECRET, 300, $now));
        $this->assertFalse(StripeApi::hasValidSignature($payload, $this->signature($payload, $now - 301), self::WEBHOOK_SECRET, 300, $now));
        $this->assertFalse(StripeApi::hasValidSignature($payload, $this->signature($payload, $now, 'whsec_outro'), self::WEBHOOK_SECRET, 300, $now));
    }

    public function test_verify_account_returns_the_stripe_account_id(): void
    {
        Http::fake(['api.stripe.com/v1/account' => Http::sequence()->push(['id' => 'acct_123'])->push(['error' => ['type' => 'invalid_request_error']], 401)]);

        $this->assertSame('acct_123', $this->stripe()->verifyAccount());
        $this->assertNull($this->stripe()->verifyAccount());
    }

    public function test_webhook_releases_the_raffle_once_with_status_from_the_api(): void
    {
        $this->activateStripe();
        Http::fake(['api.stripe.com/v1/payment_intents/pi_1*' => Http::response($this->intent())]);

        $this->postWebhook('payment_intent.succeeded', ['object' => 'payment_intent', 'id' => 'pi_1', 'status' => 'succeeded'], 't='.time().',v1=falsa')
            ->assertStatus(401);
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $this->raffle->fresh()->status);

        $this->postWebhook('payment_intent.succeeded', ['object' => 'payment_intent', 'id' => 'pi_1'])->assertOk();
        $this->postWebhook('payment_intent.succeeded', ['object' => 'payment_intent', 'id' => 'pi_1'])->assertOk();

        $this->assertSame(Raffle::STATUS_ACTIVE, $this->raffle->fresh()->status);
        $transaction = Transaction::query()->where('raffle_id', $this->raffle->id)->sole();
        $this->assertSame('stripe', $transaction->gateway);
        $this->assertSame('pi_1', $transaction->gateway_reference);
    }

    public function test_webhook_does_not_release_unpaid_or_uncovering_payment_and_answers_503_when_the_api_fails(): void
    {
        $this->activateStripe();
        Http::fake([
            'api.stripe.com/v1/payment_intents/pi_processing*' => Http::response($this->intent(['id' => 'pi_processing', 'status' => 'processing'])),
            'api.stripe.com/v1/payment_intents/pi_low*' => Http::response($this->intent(['id' => 'pi_low', 'amount' => 100, 'amount_received' => 100])),
            'api.stripe.com/v1/payment_intents/pi_down*' => Http::response(['error' => ['type' => 'api_error']], 500),
        ]);

        $this->postWebhook('payment_intent.processing', ['object' => 'payment_intent', 'id' => 'pi_processing'])->assertOk();
        $this->postWebhook('payment_intent.succeeded', ['object' => 'payment_intent', 'id' => 'pi_low', 'status' => 'succeeded', 'amount' => 10000])->assertOk();
        $this->postWebhook('payment_intent.succeeded', ['object' => 'payment_intent', 'id' => 'pi_down'])->assertStatus(503);

        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $this->raffle->fresh()->status);
        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_checkout_page_shows_stripe_pix_and_card_link(): void
    {
        $this->activateStripe();
        Http::fake([
            'api.stripe.com/v1/payment_intents/search*' => Http::response(['data' => []]),
            'api.stripe.com/v1/payment_intents' => Http::response($this->pixIntent()),
            'api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']),
            'qr.stripe.com/*' => Http::response(self::PNG, 200),
        ]);

        $this->actingAs($this->owner, 'admin')->get('/admin/'.$this->raffle->id.'/checkout')
            ->assertOk()
            ->assertSee('Pagamento seguro processado por Stripe.')
            ->assertSee('value="PIX-STRIPE-COPIA-E-COLA"', false)
            ->assertSee('data:image/png;base64,'.base64_encode(self::PNG), false)
            ->assertSee('https://checkout.stripe.com/c/pay/cs_test_1', false)
            ->assertDontSee(self::SECRET_KEY);
    }

    public function test_checkout_return_with_the_session_id_confirms_the_payment_in_the_api(): void
    {
        $this->activateStripe();
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_test_1' => Http::response(['id' => 'cs_test_1', 'payment_intent' => 'pi_1']),
            'api.stripe.com/v1/payment_intents/pi_1*' => Http::response($this->intent()),
        ]);

        $this->actingAs($this->owner, 'admin')
            ->get('/admin/'.$this->raffle->id.'/checkout/return?payment_id=cs_test_1')
            ->assertRedirect('/admin/sortition?status=mp_approved');

        $this->assertSame(Raffle::STATUS_ACTIVE, $this->raffle->fresh()->status);
        $this->assertSame('pi_1', Transaction::query()->where('raffle_id', $this->raffle->id)->sole()->gateway_reference);
    }

    public function test_platform_owner_connects_stripe_with_the_key_checked_in_the_api(): void
    {
        $this->actingAs(PlatformAdmin::factory()->create(), 'platform');
        Http::fake(['api.stripe.com/v1/account' => Http::response(['id' => 'acct_123'])]);

        $this->post(route('platform.settings.gateways.connect', ['gateway' => 'stripe']), [
            'secret_key' => self::SECRET_KEY,
            'webhook_secret' => self::WEBHOOK_SECRET,
        ])->assertRedirect(route('platform.settings.index').'#adm-pgw-stripe');

        $account = PlatformGatewayAccount::of('stripe');
        $this->assertSame(self::SECRET_KEY, $account->credential('secret_key'));
        $this->assertSame(self::WEBHOOK_SECRET, $account->credential('webhook_secret'));
        $this->assertSame('acct_123', $account->external_account_id);
        Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('Authorization', 'Bearer '.self::SECRET_KEY));

        $this->get(route('platform.settings.index'))->assertOk()
            ->assertSee('final 1234')
            ->assertSee(route('webhooks.gateway.platform', ['gateway' => 'stripe']))
            ->assertSee('payment_intent.succeeded')
            ->assertDontSee(self::SECRET_KEY)
            ->assertDontSee(self::WEBHOOK_SECRET);
    }
}
