<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use App\Models\PlatformGatewayAccount;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Gateways\GatewayPayment;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\InvalidWebhookSignatureException;
use App\Services\Gateways\Platform\AsaasPlatformGateway;
use App\Services\Gateways\Platform\MercadoPagoPlatformGateway;
use App\Services\Gateways\Platform\PlatformGateways;
use App\Services\RaffleRelease;
use App\Services\ReleaseFee;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Contas da plataforma nos gateways da taxa de liberação (etapa 2 de .claude/gateways-plataforma): credenciais
 * criptografadas, escolha do gateway ativo com reserva no .env do Mercado Pago e normalização de transactions.
 */
class PlatformGatewayAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const ENV_TOKEN = 'ENV-TOKEN';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.mercadopago.access_token' => self::ENV_TOKEN,
            'services.mercadopago.webhook_secret' => '',
        ]);
    }

    public function test_credentials_are_encrypted_at_rest_and_never_serialized(): void
    {
        $admin = PlatformAdmin::factory()->create();
        $account = PlatformGatewayAccount::factory()->create([
            'credentials' => ['access_token' => 'APP_USR-SECRET-1234', 'webhook_secret' => 'assinatura'],
            'connected_by' => $admin->id,
        ]);

        $raw = (string) DB::table('platform_gateway_accounts')->where('id', $account->id)->value('credentials');

        $this->assertStringNotContainsString('APP_USR-SECRET-1234', $raw);
        $this->assertSame('APP_USR-SECRET-1234', $account->fresh()->credential('access_token'));
        $this->assertSame('1234', $account->credentialSuffix('access_token'));
        $this->assertSame('', $account->credentialSuffix('api_key'));
        $this->assertArrayNotHasKey('credentials', $account->toArray());
        $this->assertTrue($account->connectedBy->is($admin));
    }

    public function test_gateway_is_unique_and_only_one_account_stays_active(): void
    {
        $mercadoPago = PlatformGatewayAccount::factory()->create();
        $asaas = PlatformGatewayAccount::factory()->asaas()->inactive()->create();

        $asaas->activate();

        $this->assertFalse($mercadoPago->fresh()->is_active);
        $this->assertTrue($asaas->fresh()->is_active);
        $this->assertTrue(PlatformGatewayAccount::activeAccount()->is($asaas));
        $this->assertTrue(PlatformGatewayAccount::of(AsaasPlatformGateway::KEY)->is($asaas));

        $this->expectException(QueryException::class);
        PlatformGatewayAccount::factory()->asaas()->create();
    }

    public function test_active_gateway_uses_the_saved_account_credentials(): void
    {
        PlatformGatewayAccount::factory()->create(['credentials' => ['access_token' => 'SAVED-TOKEN']]);
        Http::fake(['api.mercadopago.com/v1/payments/9001' => Http::response(['id' => 9001, 'status' => 'approved'])]);

        $gateway = (new PlatformGateways)->active();

        $this->assertInstanceOf(MercadoPagoPlatformGateway::class, $gateway);
        $gateway->fetchPayment('9001');
        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer SAVED-TOKEN'));
    }

    public function test_active_asaas_account_replaces_the_mercado_pago_env(): void
    {
        PlatformGatewayAccount::factory()->inactive()->create();
        PlatformGatewayAccount::factory()->asaas()->create();

        $gateways = new PlatformGateways;

        $this->assertInstanceOf(AsaasPlatformGateway::class, $gateways->active());
        $this->assertTrue($gateways->get(AsaasPlatformGateway::KEY)->isConfigured());
    }

    public function test_active_account_without_valid_credentials_does_not_fall_back_to_env(): void
    {
        PlatformGatewayAccount::factory()->asaas()->create(['credentials' => ['api_key' => '']]);

        $this->assertNull((new PlatformGateways)->active());
    }

    public function test_active_account_outside_the_registry_does_not_fall_back_to_env(): void
    {
        PlatformGatewayAccount::factory()->create(['gateway' => 'desconhecido']);

        $this->assertNull((new PlatformGateways)->active());
    }

    public function test_env_is_the_fallback_while_no_account_is_active(): void
    {
        PlatformGatewayAccount::factory()->asaas()->inactive()->create();

        $gateway = (new PlatformGateways)->active();

        $this->assertInstanceOf(MercadoPagoPlatformGateway::class, $gateway);
        $this->assertTrue($gateway->isConfigured());
    }

    public function test_inactive_account_is_still_used_to_consult_old_charges(): void
    {
        PlatformGatewayAccount::factory()->inactive()->create(['credentials' => ['access_token' => 'OLD-TOKEN']]);
        PlatformGatewayAccount::factory()->asaas()->create();
        Http::fake(['api.mercadopago.com/v1/payments/9001' => Http::response(['id' => 9001, 'status' => 'approved'])]);

        (new PlatformGateways)->get(MercadoPagoPlatformGateway::KEY)->fetchPayment('9001');

        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer OLD-TOKEN'));
    }

    public function test_mercado_pago_webhook_signature_uses_the_saved_secret(): void
    {
        $request = Request::create('/admin/payments/notificationMp', 'POST', ['type' => 'payment', 'data' => ['id' => '9001']]);
        PlatformGatewayAccount::factory()->create(['credentials' => ['access_token' => 'SAVED-TOKEN', 'webhook_secret' => 'segredo']]);

        $this->expectException(InvalidWebhookSignatureException::class);
        (new PlatformGateways)->get(MercadoPagoPlatformGateway::KEY)->parseWebhook($request);
    }

    public function test_approved_release_is_stored_with_the_registry_key_and_normalized_status(): void
    {
        $raffle = Raffle::factory()->awaitingPayment()->create();
        $payment = new GatewayPayment(
            id: '9001',
            status: GatewayPaymentStatus::Approved,
            rawStatus: 'approved',
            statusDetail: 'accredited',
            externalReference: ReleaseFee::reference($raffle),
            amount: ReleaseFee::amount($raffle),
            currency: 'BRL',
            collectorId: null,
        );

        $released = app(RaffleRelease::class)->approve($raffle, $payment, (new PlatformGateways)->get(MercadoPagoPlatformGateway::KEY));

        $this->assertTrue($released);
        $transaction = Transaction::query()->sole();
        $this->assertSame(MercadoPagoPlatformGateway::KEY, $transaction->gateway);
        $this->assertSame('approved', $transaction->status);
        $this->assertSame(GatewayPaymentStatus::Approved, $transaction->paymentStatus());
        $this->assertSame(Raffle::STATUS_ACTIVE, $raffle->fresh()->status);
    }

    public function test_legacy_mp_transactions_are_read_as_mercado_pago(): void
    {
        $legacy = Transaction::factory()->create(['gateway' => Transaction::LEGACY_MERCADOPAGO_GATEWAY]);
        $current = Transaction::factory()->create();
        $manual = Transaction::factory()->create(['gateway' => 'manual']);

        $this->assertSame(MercadoPagoPlatformGateway::KEY, $legacy->gatewayKey());
        $this->assertSame('Mercado Pago', $legacy->gatewayLabel());
        $this->assertSame('Mercado Pago', $current->gatewayLabel());
        $this->assertNull($manual->gatewayKey());
        $this->assertSame('manual', $manual->gatewayLabel());
        $this->assertEqualsCanonicalizing(
            [$legacy->id, $current->id],
            Transaction::query()->forGateway(MercadoPagoPlatformGateway::KEY)->pluck('id')->all()
        );
    }
}
