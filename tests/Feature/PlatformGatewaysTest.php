<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Raffle;
use App\Services\Gateways\AsaasApi;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\InvalidWebhookSignatureException;
use App\Services\Gateways\Platform\AsaasPlatformGateway;
use App\Services\Gateways\Platform\MercadoPagoPlatformGateway;
use App\Services\Gateways\Platform\PlatformGateways;
use App\Services\ReleaseFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Contrato dos gateways da plataforma (taxa de liberação, etapa 1 de .claude/gateways-plataforma): registro e os
 * adaptadores do Mercado Pago e do Asaas. Só Http::fake, com credenciais falsas.
 */
class PlatformGatewaysTest extends TestCase
{
    use RefreshDatabase;

    private const MP_TOKEN = 'PLATFORM-TOKEN';

    private const ASAAS_KEY = '$aact_hmlg_000PLATFORM0FAKE0KEY';

    private const ASAAS_WEBHOOK_TOKEN = 'platform-webhook-token';

    private const VALID_CPF = '529.982.247-25';

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.mercadopago.access_token' => self::MP_TOKEN,
            'services.mercadopago.webhook_secret' => '',
            'rifa.price_per_number' => 0.10,
            'rifa.release_fee_minimum' => 5.00,
            'rifa.release_fee_cap_percent' => 5,
        ]);

        $owner = Customer::factory()->create(['name' => 'Ana Lima']);
        $this->raffle = Raffle::factory()->awaitingPayment()->create([
            'customer_id' => $owner->id,
            'total_numbers' => 1000,
            'number_price' => 10,
            'currency' => 'BRL',
        ]);
    }

    private function asaas(): AsaasPlatformGateway
    {
        return new AsaasPlatformGateway(self::ASAAS_KEY, self::ASAAS_WEBHOOK_TOKEN);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function mpPayment(array $overrides = []): array
    {
        return array_merge([
            'id' => 9001,
            'status' => 'approved',
            'external_reference' => 'rl:'.$this->raffle->id,
            'transaction_amount' => 100.0,
            'currency_id' => 'BRL',
            'collector_id' => 77,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function asaasCharge(array $overrides = []): array
    {
        return array_merge([
            'id' => 'pay_1',
            'status' => 'RECEIVED',
            'externalReference' => 'rl:'.$this->raffle->id,
            'value' => 100.0,
            'dateCreated' => '2026-12-12',
        ], $overrides);
    }

    public function test_release_fee_and_reference(): void
    {
        $this->assertSame(100.0, ReleaseFee::amount($this->raffle));
        $this->assertSame(100.0, ReleaseFee::beforeDiscount($this->raffle));
        $this->assertSame(0.0, ReleaseFee::discount($this->raffle));
        $this->assertSame('rl:'.$this->raffle->id, ReleaseFee::reference($this->raffle));
    }

    public function test_registry_falls_back_to_the_mercado_pago_env_without_saved_account(): void
    {
        $gateways = new PlatformGateways;

        $this->assertSame(['mercadopago', 'asaas', 'stripe'], array_keys($gateways->all()));
        $this->assertInstanceOf(MercadoPagoPlatformGateway::class, $gateways->active());
        $this->assertFalse($gateways->get('asaas')->isConfigured());

        config(['services.mercadopago.access_token' => '']);
        $this->assertNull($gateways->active());
    }

    public function test_registry_rejects_unknown_gateway(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new PlatformGateways)->get('desconhecido');
    }

    public function test_mercado_pago_pix_uses_the_platform_token_and_the_new_reference(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments' => Http::response([
            'id' => 555,
            'status' => 'pending',
            'date_of_expiration' => '2026-12-13T12:00:00.000-03:00',
            'point_of_interaction' => ['transaction_data' => ['qr_code' => 'PIX-TAXA', 'qr_code_base64' => 'QUJD']],
        ])]);

        $pix = (new MercadoPagoPlatformGateway)->createReleasePix($this->raffle, 100.0);

        $this->assertNotNull($pix);
        $this->assertSame('555', $pix->id);
        $this->assertSame(GatewayPaymentStatus::Pending, $pix->status);
        $this->assertSame('PIX-TAXA', $pix->qrCode);
        $this->assertSame('QUJD', $pix->qrCodeBase64);
        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer '.self::MP_TOKEN)
            && $request['external_reference'] === 'rl:'.$this->raffle->id
            && $request['transaction_amount'] === 100.0
            && $request['payment_method_id'] === 'pix');
    }

    public function test_mercado_pago_pix_api_failure_returns_null(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments' => Http::response(['message' => 'erro'], 500)]);

        $gateway = new MercadoPagoPlatformGateway;

        $this->assertNull($gateway->createReleasePix($this->raffle, 100.0));
        $this->assertTrue($gateway->lastCallFailed());
    }

    public function test_mercado_pago_checkout_points_back_to_the_given_url(): void
    {
        Http::fake(['api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'pref-1', 'init_point' => 'https://mp.test/checkout'])]);

        $link = (new MercadoPagoPlatformGateway)->createReleaseCheckout($this->raffle, 100.0, 'http://rifa.test/volta?redirectPage=x');

        $this->assertSame('pref-1', $link?->id);
        $this->assertSame('https://mp.test/checkout', $link?->url);
        Http::assertSent(fn (HttpRequest $request) => $request['external_reference'] === 'rl:'.$this->raffle->id
            && $request['items'][0]['unit_price'] === 100.0
            && $request['items'][0]['currency_id'] === 'BRL'
            && $request['back_urls']['success'] === 'http://rifa.test/volta?redirectPage=x&status=mp_success');
    }

    public function test_mercado_pago_fetch_translates_and_separates_failure_from_not_found(): void
    {
        Http::fake([
            'api.mercadopago.com/v1/payments/9001' => Http::response($this->mpPayment()),
            'api.mercadopago.com/v1/payments/404' => Http::response(['message' => 'not found'], 404),
            'api.mercadopago.com/v1/payments/500' => Http::response(['message' => 'erro'], 500),
        ]);
        $gateway = new MercadoPagoPlatformGateway;

        $payment = $gateway->fetchPayment('9001');
        $this->assertSame('9001', $payment?->id);
        $this->assertTrue($payment?->isApproved());
        $this->assertSame(100.0, $payment?->amount);

        $this->assertNull($gateway->fetchPayment('404'));
        $this->assertFalse($gateway->lastCallFailed());

        $this->assertNull($gateway->fetchPayment('500'));
        $this->assertTrue($gateway->lastCallFailed());
    }

    public function test_mercado_pago_finds_approved_payment_by_new_reference(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [$this->mpPayment()], 'paging' => ['total' => 1]])]);

        $payment = (new MercadoPagoPlatformGateway)->findApprovedByReference($this->raffle);

        $this->assertSame('9001', $payment?->id);
        Http::assertSent(fn (HttpRequest $request) => $request['external_reference'] === 'rl:'.$this->raffle->id);
    }

    public function test_mercado_pago_accepts_the_legacy_reference(): void
    {
        $raffleId = (string) $this->raffle->id;
        Http::fake(fn (HttpRequest $request) => Http::response(['results' => $request['external_reference'] === $raffleId
            ? [$this->mpPayment(['id' => 42, 'external_reference' => $raffleId])]
            : []]));

        $payment = (new MercadoPagoPlatformGateway)->findApprovedByReference($this->raffle);

        $this->assertSame('42', $payment?->id);
    }

    public function test_mercado_pago_ignores_payment_below_the_fee_or_in_another_currency(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
            $this->mpPayment(['id' => 1, 'transaction_amount' => 99.0]),
            $this->mpPayment(['id' => 2, 'currency_id' => 'USD']),
            $this->mpPayment(['id' => 3, 'status' => 'pending']),
            $this->mpPayment(['id' => 4, 'external_reference' => 'np:'.$this->raffle->id]),
        ]])]);

        $gateway = new MercadoPagoPlatformGateway;

        $this->assertNull($gateway->findApprovedByReference($this->raffle));
        $this->assertFalse($gateway->lastCallFailed());
    }

    public function test_mercado_pago_search_failure_is_not_an_answer(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['message' => 'erro'], 503)]);

        $gateway = new MercadoPagoPlatformGateway;

        $this->assertNull($gateway->findApprovedByReference($this->raffle));
        $this->assertTrue($gateway->lastCallFailed());
    }

    public function test_mercado_pago_refund_returns_the_refunded_payment(): void
    {
        Http::fake([
            'api.mercadopago.com/v1/payments/9001/refunds' => Http::response(['id' => 1, 'status' => 'approved']),
            'api.mercadopago.com/v1/payments/9001' => Http::response($this->mpPayment(['status' => 'refunded'])),
        ]);

        $payment = (new MercadoPagoPlatformGateway)->refund('9001');

        $this->assertSame(GatewayPaymentStatus::Refunded, $payment?->status);
    }

    public function test_mercado_pago_webhook_requires_signature_when_secret_is_configured(): void
    {
        $request = Request::create('/admin/payments/notificationMp', 'POST', ['type' => 'payment', 'data' => ['id' => '9001']]);

        $this->assertSame('9001', (new MercadoPagoPlatformGateway)->parseWebhook($request));

        config(['services.mercadopago.webhook_secret' => 'segredo']);
        $this->expectException(InvalidWebhookSignatureException::class);
        (new MercadoPagoPlatformGateway)->parseWebhook($request);
    }

    public function test_asaas_pix_creates_owner_customer_with_document_and_charge(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                $request->method() === 'GET' && $path === '/v3/payments' => Http::response(['data' => []]),
                $request->method() === 'GET' && $path === '/v3/customers' => Http::response(['data' => []]),
                $request->method() === 'POST' && $path === '/v3/customers' => Http::response(['id' => 'cus_1']),
                $request->method() === 'POST' && $path === '/v3/payments' => Http::response(['id' => 'pay_9', 'status' => 'PENDING']),
                $path === '/v3/payments/pay_9/pixQrCode' => Http::response(['payload' => 'PIX-ASAAS', 'encodedImage' => 'QUJD']),
                default => Http::response([], 500),
            };
        });
        $gateway = $this->asaas();

        $this->assertTrue($gateway->requiresPayerDocument($this->raffle));
        $this->assertNull($gateway->createReleasePix($this->raffle, 100.0));

        $pix = $gateway->createReleasePix($this->raffle, 100.0, self::VALID_CPF);

        $this->assertSame('pay_9', $pix?->id);
        $this->assertSame('PIX-ASAAS', $pix?->qrCode);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === AsaasApi::SANDBOX_URL.'/customers' && $request->method() === 'POST'
            && $request['cpfCnpj'] === '52998224725'
            && $request['externalReference'] === 'owner:'.$this->raffle->customer_id
            && $request->header('access_token')[0] === self::ASAAS_KEY);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === AsaasApi::SANDBOX_URL.'/payments' && $request->method() === 'POST'
            && $request['customer'] === 'cus_1'
            && $request['billingType'] === 'PIX'
            && $request['value'] === 100.0
            && $request['externalReference'] === 'rl:'.$this->raffle->id);
    }

    public function test_asaas_pix_reuses_pending_charge_with_same_value_and_removes_other_values(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                $request->method() === 'GET' && $path === '/v3/payments' => Http::response(['data' => [
                    $this->asaasCharge(['id' => 'pay_old', 'status' => 'PENDING', 'value' => 120.0, 'dateCreated' => '2026-12-10']),
                    $this->asaasCharge(['id' => 'pay_same', 'status' => 'PENDING', 'value' => 100.0, 'dateCreated' => '2026-12-11']),
                ]]),
                $request->method() === 'DELETE' && $path === '/v3/payments/pay_old' => Http::response(['deleted' => true, 'id' => 'pay_old']),
                $path === '/v3/payments/pay_same/pixQrCode' => Http::response(['payload' => 'PIX-REUSO', 'encodedImage' => 'QUJD']),
                default => Http::response([], 500),
            };
        });

        $pix = $this->asaas()->createReleasePix($this->raffle, 100.0);

        $this->assertSame('pay_same', $pix?->id);
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/payments/pay_old'));
        Http::assertNotSent(fn (HttpRequest $request) => $request->method() === 'POST');
    }

    public function test_asaas_pix_below_minimum_or_without_key_is_not_created(): void
    {
        Http::fake();

        $this->assertNull($this->asaas()->createReleasePix($this->raffle, 4.99));
        $this->assertNull((new AsaasPlatformGateway)->createReleasePix($this->raffle, 100.0));
        $this->assertFalse((new AsaasPlatformGateway)->isConfigured());
        Http::assertNothingSent();
    }

    public function test_asaas_search_failure_is_not_an_answer(): void
    {
        Http::fake(['api-sandbox.asaas.com/*' => Http::response(['errors' => [['code' => 'x']]], 500)]);
        $gateway = $this->asaas();

        $this->assertNull($gateway->createReleasePix($this->raffle, 100.0, self::VALID_CPF));
        $this->assertTrue($gateway->lastCallFailed());

        $this->assertNull($gateway->findApprovedByReference($this->raffle));
        $this->assertTrue($gateway->lastCallFailed());
    }

    public function test_asaas_finds_approved_charge_covering_the_fee_only_by_new_reference(): void
    {
        Http::fake(['api-sandbox.asaas.com/v3/payments*' => Http::response(['data' => [
            $this->asaasCharge(['id' => 'pay_low', 'value' => 50.0, 'dateCreated' => '2026-12-12']),
            $this->asaasCharge(['id' => 'pay_legacy', 'externalReference' => (string) $this->raffle->id]),
            $this->asaasCharge(['id' => 'pay_ok', 'status' => 'CONFIRMED', 'dateCreated' => '2026-12-11']),
        ]])]);

        $payment = $this->asaas()->findApprovedByReference($this->raffle);

        $this->assertSame('pay_ok', $payment?->id);
        $this->assertSame('BRL', $payment?->currency);
        Http::assertSent(fn (HttpRequest $request) => $request['externalReference'] === 'rl:'.$this->raffle->id);
    }

    public function test_asaas_ignores_charge_below_the_fee(): void
    {
        Http::fake(['api-sandbox.asaas.com/v3/payments*' => Http::response(['data' => [$this->asaasCharge(['value' => 99.98])]])]);
        $gateway = $this->asaas();

        $this->assertNull($gateway->findApprovedByReference($this->raffle));
        $this->assertFalse($gateway->lastCallFailed());
    }

    public function test_asaas_fetch_and_refund(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                $request->method() === 'POST' && $path === '/v3/payments/pay_1/refund' => Http::response($this->asaasCharge(['status' => 'REFUNDED'])),
                $path === '/v3/payments/pay_1' => Http::response($this->asaasCharge(['status' => 'REFUNDED'])),
                default => Http::response(['errors' => []], 404),
            };
        });
        $gateway = $this->asaas();

        $this->assertSame(GatewayPaymentStatus::Refunded, $gateway->refund('pay_1')?->status);
        $this->assertNull($gateway->fetchPayment('pay_x'));
        $this->assertFalse($gateway->lastCallFailed());
    }

    public function test_asaas_webhook_requires_the_platform_token(): void
    {
        $request = Request::create('/webhook', 'POST', ['event' => 'PAYMENT_RECEIVED', 'payment' => ['id' => 'pay_1']]);
        $request->headers->set('asaas-access-token', self::ASAAS_WEBHOOK_TOKEN);

        $this->assertSame('pay_1', $this->asaas()->parseWebhook($request));

        $request->headers->set('asaas-access-token', 'outro');
        $this->expectException(InvalidWebhookSignatureException::class);
        $this->asaas()->parseWebhook($request);
    }
}
