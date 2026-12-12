<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\Gateways\CheckoutLink;
use App\Services\Gateways\GatewayConnection;
use App\Services\Gateways\GatewayPayment;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\Gateways\PaymentGateway;
use App\Services\Gateways\PaymentGateways;
use App\Services\Gateways\PixCharge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Configurações > Pagamentos com vários gateways (etapa 4 de .claude/gateways): um card por gateway pelo tipo de
 * conexão (OAuth ou chave de API), seletor do gateway ativo (gateway_accounts.is_active) e desconexão segura.
 */
class PaymentGatewaySettingsTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutVite();
        config([
            'services.mercadopago.client_id' => 'APP-1',
            'services.mercadopago.client_secret' => 'SECRET',
            'rifa.payment_gateways' => [
                MercadoPagoGateway::KEY => MercadoPagoGateway::class,
                ApiKeyGateway::KEY => ApiKeyGateway::class,
            ],
        ]);
        ApiKeyGateway::$payments = [];

        $this->owner = Customer::factory()->create(['mp_access_token' => 'OWNER-TOKEN', 'mp_user_id' => '123']);
    }

    private function connectApiKeyGateway(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/'.ApiKeyGateway::KEY.'/key', ['api_key' => ApiKeyGateway::VALID_KEY])
            ->assertRedirect('/admin/customer/payment?status=gateway_connected');
    }

    private function pendingPaymentOnApiKeyGateway(string $collector = ApiKeyGateway::ACCOUNT): NumberPayment
    {
        $raffle = Raffle::factory()->create(['customer_id' => $this->owner->id, 'number_price' => 10]);
        $payment = NumberPayment::factory()->pending()->create([
            'raffle_id' => $raffle->id,
            'gateway' => ApiKeyGateway::KEY,
            'mp_payment_id' => null,
            'mp_status' => null,
            'gateway_payment_id' => 'key-1',
            'gateway_status' => 'PENDING',
            'gateway_collector_id' => $collector,
        ]);
        ApiKeyGateway::$payments['key-1'] = new GatewayPayment(
            id: 'key-1',
            status: GatewayPaymentStatus::Pending,
            rawStatus: 'PENDING',
            statusDetail: null,
            externalReference: $payment->externalReference(),
            amount: (float) $payment->amount,
            currency: 'BRL',
            collectorId: $collector,
        );

        return $payment;
    }

    public function test_payment_page_shows_a_card_per_gateway_and_the_active_selector(): void
    {
        $html = $this->actingAs($this->owner, 'admin')->get('/admin/customer/payment')->assertOk()->getContent();

        $this->assertStringContainsString('id="sec-mp"', $html);
        $this->assertStringContainsString('id="sec-gw-'.ApiKeyGateway::KEY.'"', $html);
        $this->assertStringContainsString('action="/admin/customer/gateways/'.ApiKeyGateway::KEY.'/key"', $html);
        $this->assertStringContainsString('Conectar Chave Pix', $html);
        $this->assertStringContainsString('Onde você recebe', $html);
        $this->assertSame(1, preg_match('/<input[^>]*value="mercadopago" checked>/', $html));
        $this->assertSame(1, preg_match('/<input[^>]*value="'.ApiKeyGateway::KEY.'" disabled>/', $html));

        $this->connectApiKeyGateway();

        $html = $this->actingAs($this->owner, 'admin')->get('/admin/customer/payment?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString('Where you get paid', $html);
        $this->assertStringContainsString('Chave Pix account connected (ID '.ApiKeyGateway::ACCOUNT.')', $html);
        $this->assertStringContainsString('form="gw-disconnect-'.ApiKeyGateway::KEY.'"', $html);
        $this->assertStringNotContainsString(ApiKeyGateway::VALID_KEY, $html);
    }

    public function test_selector_is_hidden_with_a_single_gateway_in_the_registry(): void
    {
        config(['rifa.payment_gateways' => [MercadoPagoGateway::KEY => MercadoPagoGateway::class]]);

        $this->actingAs($this->owner, 'admin')->get('/admin/customer/payment')
            ->assertOk()
            ->assertSee('id="sec-mp"', false)
            ->assertDontSee('Onde você recebe');
    }

    public function test_api_key_is_checked_stored_encrypted_and_does_not_take_over_the_active_gateway(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/'.ApiKeyGateway::KEY.'/key', ['api_key' => 'wrong'])
            ->assertRedirect('/admin/customer/payment?status=gateway_key_invalid');
        $this->assertNull(GatewayAccount::of($this->owner, ApiKeyGateway::KEY));

        $this->connectApiKeyGateway();

        $account = GatewayAccount::of($this->owner, ApiKeyGateway::KEY);
        $this->assertSame(ApiKeyGateway::VALID_KEY, $account->credential('api_key'));
        $this->assertSame(ApiKeyGateway::ACCOUNT, $account->external_account_id);
        $this->assertFalse($account->is_active);
        $this->assertStringNotContainsString(ApiKeyGateway::VALID_KEY, (string) DB::table('gateway_accounts')->where('id', $account->id)->value('credentials'));
        $this->assertInstanceOf(MercadoPagoGateway::class, app(PaymentGateways::class)->forOwner($this->owner));
    }

    public function test_api_key_becomes_active_when_no_other_gateway_is_active(): void
    {
        $this->owner->disconnectMercadoPago();

        $this->connectApiKeyGateway();

        $this->assertTrue(GatewayAccount::of($this->owner, ApiKeyGateway::KEY)->is_active);
        $this->assertInstanceOf(ApiKeyGateway::class, app(PaymentGateways::class)->forOwner($this->owner));
    }

    public function test_choosing_the_active_gateway_switches_new_payments_and_survives_a_token_refresh(): void
    {
        $this->connectApiKeyGateway();

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/active', ['gateway' => ApiKeyGateway::KEY])
            ->assertRedirect('/admin/customer/payment?status=gateway_activated');

        $this->assertTrue(GatewayAccount::of($this->owner, ApiKeyGateway::KEY)->is_active);
        $this->assertFalse(GatewayAccount::of($this->owner, MercadoPagoGateway::KEY)->is_active);
        $this->assertInstanceOf(ApiKeyGateway::class, app(PaymentGateways::class)->forOwner($this->owner->fresh()));

        // Renovar o token do Mercado Pago (escrita dupla em gateway_accounts) não devolve o Mercado Pago para ativo
        $this->owner->fresh()->forceFill(['mp_access_token' => 'RENEWED-TOKEN'])->save();
        $this->assertFalse(GatewayAccount::of($this->owner, MercadoPagoGateway::KEY)->is_active);
        $this->assertInstanceOf(ApiKeyGateway::class, app(PaymentGateways::class)->forOwner($this->owner->fresh()));

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/active', ['gateway' => MercadoPagoGateway::KEY])
            ->assertRedirect('/admin/customer/payment?status=gateway_activated');
        $this->assertFalse(GatewayAccount::of($this->owner, ApiKeyGateway::KEY)->is_active);
        $this->assertInstanceOf(MercadoPagoGateway::class, app(PaymentGateways::class)->forOwner($this->owner->fresh()));
    }

    public function test_cannot_activate_a_disconnected_or_unknown_gateway(): void
    {
        foreach ([ApiKeyGateway::KEY, 'desconhecido', ''] as $key) {
            $this->actingAs($this->owner, 'admin')
                ->post('/admin/customer/gateways/active', ['gateway' => $key])
                ->assertRedirect('/admin/customer/payment?status=gateway_activate_failed');
        }

        $this->assertNull(GatewayAccount::of($this->owner, ApiKeyGateway::KEY));
        $this->assertTrue(GatewayAccount::of($this->owner, MercadoPagoGateway::KEY)->is_active);
    }

    public function test_active_gateway_without_credentials_falls_back_to_the_next_connected(): void
    {
        $this->connectApiKeyGateway();
        app(PaymentGateways::class)->activate($this->owner, ApiKeyGateway::KEY);

        GatewayAccount::of($this->owner, ApiKeyGateway::KEY)->forceFill(['credentials' => null])->save();

        $this->assertInstanceOf(MercadoPagoGateway::class, app(PaymentGateways::class)->forOwner($this->owner->fresh()));
    }

    public function test_key_route_only_accepts_api_key_gateways_of_the_registry(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/'.MercadoPagoGateway::KEY.'/key', ['api_key' => 'x'])
            ->assertNotFound();
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/desconhecido/key', ['api_key' => 'x'])
            ->assertNotFound();
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/desconhecido/disconnect')
            ->assertNotFound();
    }

    public function test_disconnect_with_a_payable_pending_asks_for_confirmation(): void
    {
        $this->connectApiKeyGateway();
        $payment = $this->pendingPaymentOnApiKeyGateway();

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/'.ApiKeyGateway::KEY.'/disconnect')
            ->assertRedirect('/admin/customer/payment?status=gateway_disconnect_pending&gateway='.ApiKeyGateway::KEY);
        $this->assertSame(ApiKeyGateway::VALID_KEY, GatewayAccount::of($this->owner, ApiKeyGateway::KEY)->credential('api_key'));
        $this->assertNotNull($payment->fresh()->checked_at);

        $this->actingAs($this->owner, 'admin')
            ->get('/admin/customer/payment?status=gateway_disconnect_pending&gateway='.ApiKeyGateway::KEY)
            ->assertSee('form="gw-disconnect-confirm-'.ApiKeyGateway::KEY.'"', false);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/customer/gateways/'.ApiKeyGateway::KEY.'/disconnect', ['confirm' => 1])
            ->assertRedirect('/admin/customer/payment?status=gateway_disconnected');

        $account = GatewayAccount::of($this->owner, ApiKeyGateway::KEY);
        $this->assertFalse($account->hasCredentials());
        $this->assertFalse($account->is_active);
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);
    }

    public function test_pending_from_another_account_of_the_gateway_needs_attention(): void
    {
        $this->connectApiKeyGateway();
        $same = $this->pendingPaymentOnApiKeyGateway();
        $other = NumberPayment::factory()->pending()->create([
            'raffle_id' => $same->raffle_id,
            'gateway' => ApiKeyGateway::KEY,
            'mp_payment_id' => null,
            'gateway_payment_id' => 'key-old',
            'gateway_collector_id' => 'acc-old',
        ]);
        $accounts = app(PaymentGateways::class)->accountsOf($this->owner->fresh());

        $this->assertSame([MercadoPagoGateway::KEY => '123', ApiKeyGateway::KEY => ApiKeyGateway::ACCOUNT], $accounts);
        $this->assertFalse($same->fresh()->isFromOtherAccount($accounts));
        $this->assertTrue($other->fresh()->isFromOtherAccount($accounts));
        $this->assertSame([$other->id], NumberPayment::query()->needsAttention($accounts)->pluck('id')->all());

        $this->actingAs($this->owner, 'admin')
            ->get('/admin/sortition/'.$same->raffle_id.'/listSortition?tab=payments')
            ->assertOk()
            ->assertSee('Este pagamento foi gerado na conta acc-old do Chave Pix');
    }
}

/**
 * Gateway em memória conectado por chave de API (molde do Asaas): a conta fica em gateway_accounts.
 */
class ApiKeyGateway implements PaymentGateway
{
    public const KEY = 'keypix';

    public const VALID_KEY = 'secret-api-key';

    public const ACCOUNT = 'acc-9';

    /** @var array<string, GatewayPayment> */
    public static array $payments = [];

    public function __construct(private Customer $owner) {}

    private function account(): ?GatewayAccount
    {
        return GatewayAccount::of($this->owner, self::KEY);
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Chave Pix';
    }

    public function isConnected(): bool
    {
        return (string) $this->account()?->credential('api_key') !== '';
    }

    public static function connection(): GatewayConnection
    {
        return GatewayConnection::ApiKey;
    }

    public function connectUrl(): ?string
    {
        return null;
    }

    public function connectWithApiKey(string $apiKey): bool
    {
        if ($apiKey !== self::VALID_KEY) {
            return false;
        }

        GatewayAccount::storeApiKey($this->owner, self::KEY, $apiKey, self::ACCOUNT);

        return true;
    }

    public function disconnect(): void
    {
        GatewayAccount::clearCredentials($this->owner, self::KEY);
    }

    public function accountId(): ?string
    {
        return $this->account()?->external_account_id;
    }

    public function supportsCheckout(): bool
    {
        return false;
    }

    public function requiresBuyerDocument(Customer $buyer): bool
    {
        return false;
    }

    public function createPix(NumberPayment $payment, Raffle $raffle, Customer $buyer, ?string $buyerDocument = null): ?PixCharge
    {
        return null;
    }

    public function createCheckout(NumberPayment $payment, Raffle $raffle): ?CheckoutLink
    {
        return null;
    }

    public function expireCheckout(string $referenceId): bool
    {
        return false;
    }

    public function fetchPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        return self::$payments[$gatewayPaymentId] ?? null;
    }

    public function findByReference(string $externalReference): ?GatewayPayment
    {
        return null;
    }

    public function searchByReference(string $externalReference): ?array
    {
        return [];
    }

    public function cancelPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        return null;
    }

    public function parseWebhook(Request $request): ?string
    {
        return null;
    }

    public function lastCallFailed(): bool
    {
        return false;
    }

    public function flagRejectedCredentials(): void {}

    public static function mapStatus(string $status): GatewayPaymentStatus
    {
        return $status === 'RECEIVED' ? GatewayPaymentStatus::Approved : GatewayPaymentStatus::Pending;
    }

    public static function rawStatusesFor(GatewayPaymentStatus ...$statuses): array
    {
        return array_values(array_filter(['PENDING', 'RECEIVED'], fn (string $raw): bool => in_array(self::mapStatus($raw), $statuses, true)));
    }
}
