<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\PlatformGatewayAccount;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Gateways\AsaasApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Liberação da rifa pelo contrato dos gateways da plataforma (RaffleRelease): webhook genérico e rota antiga, retorno do
 * checkout, tela de liberação com Mercado Pago e Asaas. Status sempre da API, valor/moeda conferidos e uma transação por
 * pagamento. Só Http::fake, com credenciais falsas.
 */
class RaffleReleaseTest extends TestCase
{
    use RefreshDatabase;

    private const ASAAS_KEY = '$aact_hmlg_000PLATFORM0FAKE0KEY';

    private const ASAAS_WEBHOOK_TOKEN = 'platform-webhook-token';

    private const VALID_CPF = '529.982.247-25';

    private Customer $owner;

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config([
            'services.mercadopago.access_token' => 'PLATFORM-TOKEN',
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

    /**
     * Pagamento do Mercado Pago que paga a taxa (R$ 100,00) da rifa.
     *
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
            'transaction_details' => ['total_paid_amount' => 100.0],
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

    private function activateAsaas(): void
    {
        PlatformGatewayAccount::factory()->asaas()->create([
            'credentials' => ['api_key' => self::ASAAS_KEY, 'webhook_token' => self::ASAAS_WEBHOOK_TOKEN],
        ]);
    }

    private function postMercadoPagoWebhook(string $uri = '/webhooks/mercadopago/platform'): TestResponse
    {
        return $this->postJson($uri.'?data_id=9001&type=payment', ['type' => 'payment', 'data' => ['id' => '9001']]);
    }

    public function test_mercado_pago_webhook_releases_the_raffle_once_with_status_from_the_api(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/9001' => Http::response($this->mpPayment())]);

        $this->postMercadoPagoWebhook()->assertOk();
        $this->postMercadoPagoWebhook()->assertOk();

        $this->assertSame(Raffle::STATUS_ACTIVE, $this->raffle->fresh()->status);
        $transaction = Transaction::query()->where('raffle_id', $this->raffle->id)->sole();
        $this->assertSame('mercadopago', $transaction->gateway);
        $this->assertSame('9001', $transaction->gateway_reference);
        $this->assertSame('approved', $transaction->status);
        $this->assertSame('approved', $transaction->gateway_status);
        $this->assertSame(100.0, (float) json_decode($transaction->payload, true)['total_paid_amount']);
    }

    public function test_webhook_ignores_payment_below_the_fee_in_another_currency_or_not_approved(): void
    {
        foreach ([['transaction_amount' => 99.0], ['currency_id' => 'USD'], ['status' => 'pending'], ['external_reference' => 'np:5']] as $override) {
            Http::fake(['api.mercadopago.com/v1/payments/9001' => Http::response($this->mpPayment($override))]);

            $this->postMercadoPagoWebhook()->assertOk();
        }

        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $this->raffle->fresh()->status);
        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_webhook_answers_503_when_the_api_fails_and_404_for_unknown_gateway(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/9001' => Http::response(['message' => 'erro'], 500)]);

        $this->postMercadoPagoWebhook()->assertStatus(503);
        $this->postJson('/webhooks/paypal/platform', ['type' => 'payment'])->assertNotFound();

        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $this->raffle->fresh()->status);
    }

    public function test_mercado_pago_webhook_checks_signature_only_when_a_secret_is_configured(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/9001' => Http::response($this->mpPayment())]);
        config(['services.mercadopago.webhook_secret' => 'segredo']);

        $this->postMercadoPagoWebhook()->assertStatus(401);
        Http::assertNothingSent();

        $ts = (string) now()->getTimestamp();
        $signature = hash_hmac('sha256', 'id:9001;request-id:req-1;ts:'.$ts.';', 'segredo');
        $this->withHeaders(['x-signature' => 'ts='.$ts.',v1='.$signature, 'x-request-id' => 'req-1'])
            ->postMercadoPagoWebhook()
            ->assertOk();

        $this->assertSame(Raffle::STATUS_ACTIVE, $this->raffle->fresh()->status);
    }

    public function test_legacy_notification_route_understands_the_new_and_the_old_reference(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/9001' => Http::response($this->mpPayment(['external_reference' => (string) $this->raffle->id]))]);

        $this->postMercadoPagoWebhook('/admin/payments/notificationMp')->assertOk();
        $this->assertSame(Raffle::STATUS_ACTIVE, $this->raffle->fresh()->status);

        $other = Raffle::factory()->awaitingPayment()->create(['customer_id' => $this->owner->id, 'total_numbers' => 1000, 'number_price' => 10, 'currency' => 'BRL']);
        Http::fake(['api.mercadopago.com/v1/payments/9002' => Http::response($this->mpPayment(['id' => 9002, 'external_reference' => 'rl:'.$other->id]))]);

        $this->get('/admin/payments/notificationMp?redirectPage=adminPanel&payment_id=9002&external_reference=rl:'.$other->id)
            ->assertRedirect('/admin/sortition?status=mp_approved');
        $this->assertSame(Raffle::STATUS_ACTIVE, $other->fresh()->status);
    }

    public function test_mercado_pago_charges_notify_the_generic_platform_webhook(): void
    {
        URL::forceRootUrl('https://rifa.test');
        URL::forceScheme('https');
        Http::fake([
            'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => []]),
            'api.mercadopago.com/v1/payments' => Http::response(['id' => 1, 'status' => 'pending', 'point_of_interaction' => ['transaction_data' => ['qr_code' => 'PIX', 'qr_code_base64' => 'QUJD']]]),
            'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'PREF-1', 'init_point' => 'https://mp.test/checkout/PREF-1']),
        ]);

        $this->actingAs($this->owner, 'admin')->get('/admin/'.$this->raffle->id.'/checkout')->assertOk();

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/v1/payments')
            && $request['notification_url'] === 'https://rifa.test/webhooks/mercadopago/platform'
            && $request['external_reference'] === 'rl:'.$this->raffle->id);
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/checkout/preferences')
            && $request['notification_url'] === 'https://rifa.test/webhooks/mercadopago/platform'
            && str_starts_with($request['back_urls']['success'], 'https://rifa.test/admin/'.$this->raffle->id.'/checkout/return'));
    }

    public function test_checkout_return_confirms_the_payment_in_the_api(): void
    {
        Http::fake([
            'api.mercadopago.com/v1/payments/9001' => Http::response($this->mpPayment()),
            'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => []]),
        ]);

        $this->actingAs($this->owner, 'admin')
            ->get('/admin/'.$this->raffle->id.'/checkout/return?status=mp_success&payment_id=9001')
            ->assertRedirect('/admin/sortition?status=mp_approved');

        $this->assertSame(Raffle::STATUS_ACTIVE, $this->raffle->fresh()->status);
    }

    public function test_checkout_return_without_payment_found_does_not_release(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => []])]);

        $this->actingAs($this->owner, 'admin')
            ->get('/admin/'.$this->raffle->id.'/checkout/return?status=mp_failure')
            ->assertRedirect('/admin/sortition?status=mp_not_approved');

        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $this->raffle->fresh()->status);
    }

    public function test_asaas_checkout_asks_for_document_then_shows_pix_without_card(): void
    {
        $this->activateAsaas();
        $customers = [];
        Http::fake(function (HttpRequest $request) use (&$customers) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                $request->method() === 'GET' && $path === '/v3/payments' => Http::response(['data' => $customers === [] ? [] : [$this->asaasCharge(['id' => 'pay_9', 'status' => 'PENDING'])]]),
                $request->method() === 'GET' && $path === '/v3/customers' => Http::response(['data' => $customers]),
                $request->method() === 'POST' && $path === '/v3/customers' => Http::response($customers[] = ['id' => 'cus_1']),
                $request->method() === 'POST' && $path === '/v3/payments' => Http::response(['id' => 'pay_9', 'status' => 'PENDING']),
                $path === '/v3/payments/pay_9/pixQrCode' => Http::response(['payload' => 'PIX-ASAAS', 'encodedImage' => 'QUJD']),
                default => Http::response([], 500),
            };
        });

        $this->actingAs($this->owner, 'admin')->get('/admin/'.$this->raffle->id.'/checkout')
            ->assertOk()
            ->assertSee('name="document"', false)
            ->assertSee('Pagamento seguro processado por Asaas.')
            ->assertDontSee('id="adm-checkout-card"', false)
            ->assertDontSee('api.mercadopago.com', false);

        $this->actingAs($this->owner, 'admin')->post('/admin/'.$this->raffle->id.'/checkout/pix', ['document' => '111.111.111-11'])
            ->assertRedirect('/admin/'.$this->raffle->id.'/checkout')
            ->assertSessionHas('toast', ['danger', __('admin.checkout.document.invalid')]);

        $this->actingAs($this->owner, 'admin')->post('/admin/'.$this->raffle->id.'/checkout/pix', ['document' => self::VALID_CPF])
            ->assertRedirect('/admin/'.$this->raffle->id.'/checkout')
            ->assertSessionMissing('toast')
            ->assertSessionMissing('_old_input');

        $this->actingAs($this->owner, 'admin')->get('/admin/'.$this->raffle->id.'/checkout')
            ->assertOk()
            ->assertSee('value="PIX-ASAAS"', false)
            ->assertDontSee('name="document"', false);

        Http::assertSent(fn (HttpRequest $request) => $request->url() === AsaasApi::SANDBOX_URL.'/customers' && $request->method() === 'POST'
            && $request['cpfCnpj'] === '52998224725');
        Http::assertSentCount(11);
    }

    public function test_asaas_status_polling_and_webhook_release_the_raffle(): void
    {
        $this->activateAsaas();
        Http::fake([
            'api-sandbox.asaas.com/v3/payments/pay_1' => Http::response($this->asaasCharge()),
            'api-sandbox.asaas.com/v3/payments*' => Http::response(['data' => [$this->asaasCharge(['status' => 'PENDING'])]]),
        ]);

        $this->actingAs($this->owner, 'admin')->getJson('/admin/'.$this->raffle->id.'/checkout/status')
            ->assertOk()
            ->assertJson(['status' => 'pending']);

        $this->postJson('/webhooks/asaas/platform', ['event' => 'PAYMENT_RECEIVED', 'payment' => ['id' => 'pay_1']], ['asaas-access-token' => 'outro'])
            ->assertStatus(401);

        $this->postJson('/webhooks/asaas/platform', ['event' => 'PAYMENT_RECEIVED', 'payment' => ['id' => 'pay_1']], ['asaas-access-token' => self::ASAAS_WEBHOOK_TOKEN])
            ->assertOk();

        $this->assertSame(Raffle::STATUS_ACTIVE, $this->raffle->fresh()->status);
        $transaction = Transaction::query()->where('raffle_id', $this->raffle->id)->sole();
        $this->assertSame('asaas', $transaction->gateway);
        $this->assertSame('pay_1', $transaction->gateway_reference);
    }

    public function test_asaas_status_polling_finds_the_paid_charge(): void
    {
        $this->activateAsaas();
        Http::fake(['api-sandbox.asaas.com/v3/payments*' => Http::response(['data' => [$this->asaasCharge(['status' => 'CONFIRMED'])]])]);

        $this->actingAs($this->owner, 'admin')->getJson('/admin/'.$this->raffle->id.'/checkout/status')
            ->assertOk()
            ->assertJson(['status' => 'paid', 'redirect' => url('/admin/sortition?status=mp_approved')]);

        $this->assertSame(Raffle::STATUS_ACTIVE, $this->raffle->fresh()->status);
        $this->assertSame('asaas', Transaction::query()->where('raffle_id', $this->raffle->id)->sole()->gateway);
    }

    public function test_checkout_warns_when_the_fee_is_below_the_gateway_minimum(): void
    {
        $this->activateAsaas();
        config(['rifa.release_fee_minimum' => 0]);
        $small = Raffle::factory()->awaitingPayment()->create(['customer_id' => $this->owner->id, 'total_numbers' => 10, 'number_price' => 10, 'currency' => 'BRL']);
        Http::fake(['api-sandbox.asaas.com/v3/payments*' => Http::response(['data' => []])]);

        $this->actingAs($this->owner, 'admin')->get('/admin/'.$small->id.'/checkout')
            ->assertOk()
            ->assertSee('abaixo do mínimo aceito por Asaas', false)
            ->assertDontSee('name="document"', false);

        Http::assertSentCount(1);
    }

    public function test_checkout_warns_when_no_gateway_is_configured(): void
    {
        config(['services.mercadopago.access_token' => '']);
        Http::fake();

        $this->actingAs($this->owner, 'admin')->get('/admin/'.$this->raffle->id.'/checkout')
            ->assertOk()
            ->assertSee(__('admin.checkout.not_configured'))
            ->assertDontSee('id="adm-checkout-card"', false);

        Http::assertNothingSent();
    }
}
