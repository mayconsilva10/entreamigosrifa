<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\GatewayCustomer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\Gateways\AsaasGateway;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\Gateways\PaymentGateways;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Asaas (etapa 5 de .claude/gateways): conexão pela chave de API, webhook com token, Pix com CPF do comprador e baixa
 * sempre pelo status consultado na API. Só Http::fake, com chaves falsas.
 */
class AsaasGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const SANDBOX_KEY = '$aact_hmlg_000FAKE0KEY0FOR0TESTS';

    private const OTHER_SANDBOX_KEY = '$aact_hmlg_111OTHER0FAKE0KEY';

    private const PRODUCTION_KEY = '$aact_prod_000FAKE0KEY0FOR0TESTS';

    private const WALLET = 'wallet-owner-1';

    private const VALID_CPF = '529.982.247-25';

    private Customer $owner;

    private Customer $buyer;

    private Raffle $raffle;

    /** @var array<string, array{0: int, 1: array<string, mixed>}|callable> respostas fake por "MÉTODO caminho" */
    private array $routes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutVite();
        config([
            'rifa.checkout_lock_wait_seconds' => 0,
            'rifa.payment_gateways' => [AsaasGateway::KEY => AsaasGateway::class],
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

            return $route === null ? Http::response(['errors' => [['code' => 'not_found']]], 404) : Http::response($route[1], $route[0]);
        });
    }

    private function fakeRoute(string $route, int $status, array $body = []): void
    {
        $this->routes[$route] = [$status, $body];
    }

    private function connectOwner(?string $webhookToken = 'hook-token-1234567890-abcdefghijklmnop'): GatewayAccount
    {
        return GatewayAccount::storeApiKey($this->owner, AsaasGateway::KEY, self::SANDBOX_KEY, self::WALLET, ['webhook_token' => $webhookToken, 'webhook_id' => 'wh_1']);
    }

    /**
     * @return array<string, mixed>
     */
    private function asaasPayment(NumberPayment $payment, string $status, ?float $value = null, bool $deleted = false): array
    {
        return [
            'object' => 'payment',
            'id' => 'pay_'.$payment->id,
            'customer' => 'cus_1',
            'value' => $value ?? $payment->amount,
            'netValue' => ($value ?? $payment->amount) - 0.99,
            'billingType' => 'PIX',
            'status' => $status,
            'externalReference' => $payment->externalReference(),
            'deleted' => $deleted,
            'dateCreated' => now()->format('Y-m-d'),
        ];
    }

    private function fakePixCreation(): void
    {
        $this->fakeRoute('GET /v3/payments', 200, ['object' => 'list', 'totalCount' => 0, 'data' => []]);
        $this->fakeRoute('POST /v3/customers', 200, ['object' => 'customer', 'id' => 'cus_new']);
        $this->routes['POST /v3/payments'] = fn (Request $request) => [200, ['object' => 'payment', 'id' => 'pay_created', 'status' => 'PENDING', 'externalReference' => $request['externalReference']]];
        $this->fakeRoute('GET /v3/payments/pay_created/pixQrCode', 200, ['encodedImage' => 'QR-IMAGE', 'payload' => 'PIX-COPIA-E-COLA', 'expirationDate' => now()->addYear()->format('Y-m-d H:i:s')]);
    }

    private function requestPix(array $body = []): TestResponse
    {
        return $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix', $body);
    }

    private function pendingAsaasPayment(): NumberPayment
    {
        $payment = NumberPayment::factory()->pending()->create([
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'amount' => 20,
            'numbers' => [3, 7],
            'gateway' => AsaasGateway::KEY,
            'mp_payment_id' => null,
            'mp_status' => null,
            'gateway_status' => 'PENDING',
            'gateway_collector_id' => self::WALLET,
        ]);
        $payment->forceFill(['gateway_payment_id' => 'pay_'.$payment->id])->save();

        return $payment;
    }

    private function notify(NumberPayment $payment, string $event, ?string $token = 'hook-token-1234567890-abcdefghijklmnop'): TestResponse
    {
        $headers = $token === null ? [] : ['asaas-access-token' => $token];

        return $this->postJson('/webhooks/asaas/owner/'.$this->owner->id, ['event' => $event, 'payment' => ['id' => 'pay_'.$payment->id, 'status' => 'RECEIVED']], $headers);
    }

    public function test_key_with_unknown_prefix_is_refused_without_calling_the_api(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/asaas/key', ['api_key' => 'chave-qualquer'])
            ->assertRedirect('/admin/customer/payment?status=gateway_key_invalid');

        $this->assertNull(GatewayAccount::of($this->owner, AsaasGateway::KEY));
        Http::assertNothingSent();
    }

    public function test_invalid_key_is_not_saved(): void
    {
        $this->fakeRoute('GET /v3/wallets', 401, ['errors' => [['code' => 'invalid_access_token']]]);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/asaas/key', ['api_key' => self::SANDBOX_KEY])
            ->assertRedirect('/admin/customer/payment?status=gateway_key_invalid');

        $this->assertNull(GatewayAccount::of($this->owner, AsaasGateway::KEY));
        Http::assertSent(fn (Request $request) => $request->url() === AsaasGateway::SANDBOX_URL.'/wallets' && $request->header('access_token')[0] === self::SANDBOX_KEY);
    }

    public function test_valid_key_is_checked_on_wallets_and_creates_the_webhook_with_a_token_on_https(): void
    {
        URL::forceRootUrl('https://rifa.example');
        URL::forceScheme('https');
        $this->fakeRoute('GET /v3/wallets', 200, ['object' => 'list', 'data' => [['object' => 'wallet', 'id' => self::WALLET]]]);
        $this->fakeRoute('GET /v3/webhooks', 200, ['object' => 'list', 'data' => []]);
        $this->fakeRoute('POST /v3/webhooks', 200, ['id' => 'wh_created']);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/asaas/key', ['api_key' => self::SANDBOX_KEY])
            ->assertRedirect('/admin/customer/payment?status=gateway_connected');

        $account = GatewayAccount::of($this->owner, AsaasGateway::KEY);
        $this->assertSame(self::WALLET, $account->external_account_id);
        $this->assertTrue($account->is_active);
        $this->assertSame(self::SANDBOX_KEY, $account->credential('api_key'));
        $this->assertSame('wh_created', $account->credential('webhook_id'));
        $this->assertGreaterThanOrEqual(32, strlen($account->credential('webhook_token')));
        $this->assertStringNotContainsString(self::SANDBOX_KEY, (string) DB::table('gateway_accounts')->value('credentials'));

        Http::assertSent(function (Request $request) use ($account) {
            return $request->method() === 'POST'
                && $request->url() === AsaasGateway::SANDBOX_URL.'/webhooks'
                && $request['url'] === 'https://rifa.example/webhooks/asaas/owner/'.$this->owner->id
                && $request['authToken'] === $account->credential('webhook_token')
                && in_array('PAYMENT_RECEIVED', $request['events'], true)
                && in_array('PAYMENT_REFUNDED', $request['events'], true)
                && $request['enabled'] === true;
        });

        $this->assertSame(self::WALLET, app(PaymentGateways::class)->forOwner($this->owner)?->accountId());
    }

    public function test_production_key_uses_the_production_api_and_no_webhook_is_created_without_https(): void
    {
        $this->fakeRoute('GET /v3/wallets', 200, ['object' => 'list', 'data' => [['object' => 'wallet', 'id' => self::WALLET]]]);

        $this->assertTrue(app(PaymentGateways::class)->get(AsaasGateway::KEY, $this->owner)->connectWithApiKey(self::PRODUCTION_KEY));

        Http::assertSent(fn (Request $request) => $request->url() === AsaasGateway::PRODUCTION_URL.'/wallets');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/webhooks'));
        $this->assertSame('', GatewayAccount::of($this->owner, AsaasGateway::KEY)->credential('webhook_token'));
    }

    public function test_pix_asks_for_the_buyer_cpf_then_creates_customer_and_charge_on_the_owner_account(): void
    {
        $this->connectOwner();
        $this->fakePixCreation();

        $this->requestPix()->assertStatus(422)->assertJson(['code' => 'document_required']);
        $this->requestPix(['document' => '111.111.111-11'])->assertStatus(422)->assertJson(['code' => 'document_invalid']);
        $this->assertSame(0, NumberPayment::query()->count());
        Http::assertNothingSent();

        $this->requestPix(['document' => self::VALID_CPF])
            ->assertOk()
            ->assertJson(['qr_code' => 'PIX-COPIA-E-COLA', 'qr_code_base64' => 'QR-IMAGE']);

        $payment = NumberPayment::query()->sole();
        $this->assertSame(AsaasGateway::KEY, $payment->gateway);
        $this->assertSame('pay_created', $payment->gateway_payment_id);
        $this->assertSame(self::WALLET, $payment->gateway_collector_id);
        $this->assertNull($payment->mp_payment_id);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/customers')
            && $request['cpfCnpj'] === '52998224725' && $request['notificationDisabled'] === true);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v3/payments')
            && $request['customer'] === 'cus_new' && $request['billingType'] === 'PIX' && (float) $request['value'] === 20.0
            && $request['dueDate'] === now('America/Sao_Paulo')->format('Y-m-d') && $request['externalReference'] === 'np:'.$payment->id);

        $remembered = GatewayCustomer::query()->sole();
        $this->assertSame('cus_new', $remembered->external_customer_id);
        $this->assertSame(self::WALLET, $remembered->external_account_id);
        $this->assertStringNotContainsString('52998224725', json_encode($remembered->getAttributes()));
    }

    public function test_pix_for_a_known_buyer_reuses_the_customer_without_asking_the_cpf(): void
    {
        $account = $this->connectOwner();
        GatewayCustomer::remember($account, $this->buyer, 'cus_known');
        $this->fakePixCreation();

        $this->requestPix()->assertOk()->assertJson(['qr_code' => 'PIX-COPIA-E-COLA']);

        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/customers'));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v3/payments') && $request['customer'] === 'cus_known');
    }

    public function test_pix_reuses_a_pending_charge_with_the_same_reference_instead_of_charging_again(): void
    {
        $account = $this->connectOwner();
        GatewayCustomer::remember($account, $this->buyer, 'cus_known');
        $this->fakePixCreation();
        $this->routes['GET /v3/payments'] = fn (Request $request) => [200, ['object' => 'list', 'data' => [
            ['id' => 'pay_created', 'status' => 'PENDING', 'value' => 20, 'externalReference' => $request['externalReference']],
        ]]];

        $this->requestPix()->assertOk();

        $this->assertSame('pay_created', NumberPayment::query()->sole()->gateway_payment_id);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v3/payments'));
    }

    public function test_pix_below_the_asaas_minimum_or_with_api_failure_is_not_created(): void
    {
        $account = $this->connectOwner();
        GatewayCustomer::remember($account, $this->buyer, 'cus_known');
        $this->raffle->update(['number_price' => 2]);

        $this->requestPix()->assertStatus(502);
        $this->assertSame(0, NumberPayment::query()->count());
        Http::assertNothingSent();

        $this->raffle->update(['number_price' => 10]);
        $this->fakePixCreation();
        $this->fakeRoute('GET /v3/payments/pay_created/pixQrCode', 500);
        $this->fakeRoute('DELETE /v3/payments/pay_created', 200, ['deleted' => true, 'id' => 'pay_created']);

        $this->requestPix()->assertStatus(502);
        $this->assertSame(0, NumberPayment::query()->count());
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/payments/pay_created'));
    }

    public function test_webhook_with_the_right_token_approves_with_the_status_read_from_the_api(): void
    {
        $this->connectOwner();
        $payment = $this->pendingAsaasPayment();
        $this->fakeRoute('GET /v3/payments/pay_'.$payment->id, 200, $this->asaasPayment($payment, 'RECEIVED'));

        $this->notify($payment, 'PAYMENT_RECEIVED')->assertOk();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->status);
        $this->assertSame('RECEIVED', $payment->gateway_status);
        $this->assertSame([3, 7], $this->raffle->numbersOfCustomer($this->buyer->id)['paid']);
    }

    public function test_webhook_with_wrong_or_missing_token_is_refused_without_consulting(): void
    {
        $this->connectOwner();
        $payment = $this->pendingAsaasPayment();

        $this->notify($payment, 'PAYMENT_RECEIVED', 'wrong-token')->assertStatus(401);
        $this->notify($payment, 'PAYMENT_RECEIVED', null)->assertStatus(401);

        Http::assertNothingSent();
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->refresh()->status);
    }

    public function test_body_status_is_ignored_and_pending_in_the_api_does_not_approve(): void
    {
        $this->connectOwner();
        $payment = $this->pendingAsaasPayment();
        $this->fakeRoute('GET /v3/payments/pay_'.$payment->id, 200, $this->asaasPayment($payment, 'PENDING'));

        $this->notify($payment, 'PAYMENT_RECEIVED')->assertOk();

        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->refresh()->status);
        $this->assertSame([], $this->raffle->numbersOfCustomer($this->buyer->id)['paid']);
    }

    public function test_refund_after_approval_releases_the_numbers(): void
    {
        $this->connectOwner();
        $payment = $this->pendingAsaasPayment();
        $this->fakeRoute('GET /v3/payments/pay_'.$payment->id, 200, $this->asaasPayment($payment, 'RECEIVED'));
        $this->notify($payment, 'PAYMENT_RECEIVED')->assertOk();

        $this->fakeRoute('GET /v3/payments/pay_'.$payment->id, 200, $this->asaasPayment($payment, 'REFUNDED'));
        $this->notify($payment, 'PAYMENT_REFUNDED')->assertOk();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_REFUNDED, $payment->status);
        $this->assertSame(NumberPayment::ISSUE_REFUNDED_AFTER_APPROVAL, $payment->issue);
        $this->assertSame([], $this->raffle->numbersOfCustomer($this->buyer->id)['paid']);
    }

    public function test_overdue_charge_expires_the_payment(): void
    {
        $this->connectOwner();
        $payment = $this->pendingAsaasPayment();
        $this->fakeRoute('GET /v3/payments/pay_'.$payment->id, 200, $this->asaasPayment($payment, 'OVERDUE'));

        $this->notify($payment, 'PAYMENT_OVERDUE')->assertOk();

        $this->assertSame(NumberPayment::STATUS_EXPIRED, $payment->refresh()->status);
    }

    public function test_api_failure_on_webhook_answers_503_and_changes_nothing(): void
    {
        $this->connectOwner();
        $payment = $this->pendingAsaasPayment();
        $this->fakeRoute('GET /v3/payments/pay_'.$payment->id, 500);

        $this->notify($payment, 'PAYMENT_RECEIVED')->assertStatus(503);

        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->refresh()->status);
    }

    public function test_key_revoked_on_the_asaas_side_flags_the_account_to_reconnect(): void
    {
        $this->connectOwner();
        $payment = $this->pendingAsaasPayment();
        $this->fakeRoute('GET /v3/payments/pay_'.$payment->id, 401, ['errors' => [['code' => 'invalid_access_token']]]);

        $this->notify($payment, 'PAYMENT_RECEIVED')->assertStatus(503);

        $this->assertNotNull(GatewayAccount::of($this->owner, AsaasGateway::KEY)->token_error_at);
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->refresh()->status);
    }

    public function test_cancelled_charge_comes_back_as_cancelled_from_the_deleted_flag(): void
    {
        $this->connectOwner();
        $payment = $this->pendingAsaasPayment();
        $this->fakeRoute('DELETE /v3/payments/pay_'.$payment->id, 200, ['deleted' => true, 'id' => 'pay_'.$payment->id]);
        $this->fakeRoute('GET /v3/payments/pay_'.$payment->id, 200, $this->asaasPayment($payment, 'PENDING', deleted: true));

        $cancelled = app(PaymentGateways::class)->get(AsaasGateway::KEY, $this->owner)->cancelPayment('pay_'.$payment->id);

        $this->assertSame(GatewayPaymentStatus::Cancelled, $cancelled?->status);
        $this->assertSame('DELETED', $cancelled->rawStatus);
    }

    public function test_status_mapping_and_card_checkout_hidden(): void
    {
        $this->assertSame(GatewayPaymentStatus::Approved, AsaasGateway::mapStatus('CONFIRMED'));
        $this->assertSame(GatewayPaymentStatus::Pending, AsaasGateway::mapStatus('AWAITING_RISK_ANALYSIS'));
        $this->assertSame(GatewayPaymentStatus::ChargedBack, AsaasGateway::mapStatus('CHARGEBACK_REQUESTED'));
        $this->assertSame(GatewayPaymentStatus::Pending, AsaasGateway::mapStatus('ALGO_NOVO'));
        $this->assertSame(['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH'], AsaasGateway::rawStatusesFor(GatewayPaymentStatus::Approved));

        $this->connectOwner();
        $html = $this->actingAs($this->buyer, 'website')->get('/share/moto')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/window\.__RAFFLE__ = (\{.*\});/', $html, $match));
        $data = json_decode($match[1], true);
        $this->assertSame(url('/checkout/moto/pix'), $data['endpoints']['pix'] ?? null);
        $this->assertNull($data['endpoints']['mercadoPago'] ?? null);
    }

    public function test_pending_created_before_switching_to_another_asaas_account_needs_attention(): void
    {
        config(['rifa.payment_gateways' => [MercadoPagoGateway::KEY => MercadoPagoGateway::class, AsaasGateway::KEY => AsaasGateway::class]]);
        $this->connectOwner();
        $payment = $this->pendingAsaasPayment();

        GatewayAccount::storeApiKey($this->owner, AsaasGateway::KEY, self::OTHER_SANDBOX_KEY, 'wallet-other', []);

        $accounts = app(PaymentGateways::class)->accountsOf($this->owner);
        $this->assertSame('wallet-other', $accounts[AsaasGateway::KEY]);
        $this->assertTrue($payment->refresh()->isFromOtherAccount($accounts));
        $this->assertTrue(NumberPayment::query()->needsAttention($accounts)->whereKey($payment->id)->exists());
    }

    public function test_disconnect_removes_the_webhook_and_the_credentials(): void
    {
        $this->connectOwner();
        $this->fakeRoute('DELETE /v3/webhooks/wh_1', 200, ['deleted' => true]);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/asaas/disconnect')
            ->assertRedirect('/admin/customer/payment?status=gateway_disconnected');

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/webhooks/wh_1'));
        $account = GatewayAccount::of($this->owner, AsaasGateway::KEY);
        $this->assertFalse($account->hasCredentials());
        $this->assertSame('', $account->credential('webhook_token'));
    }
}
