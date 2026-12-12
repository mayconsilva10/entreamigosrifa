<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\Gateways\CheckoutLink;
use App\Services\Gateways\GatewayConnection;
use App\Services\Gateways\GatewayPayment;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\InvalidWebhookSignatureException;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\Gateways\PaymentGateway;
use App\Services\Gateways\PixCharge;
use App\Services\NumberPaymentSync;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Baixa e checkout pelo contrato PaymentGateway: um gateway só de Pix (fake, sem HTTP) cobra, recebe o webhook genérico
 * e dá baixa; pagamentos antigos continuam sendo consultados no gateway em que nasceram.
 */
class GatewayCheckoutContractTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    private Customer $buyer;

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'rifa.checkout_lock_wait_seconds' => 0,
            'rifa.payment_gateways' => [PixOnlyGateway::KEY => PixOnlyGateway::class],
        ]);
        PixOnlyGateway::reset();

        $this->owner = Customer::factory()->create();
        $this->buyer = Customer::factory()->create();
        $this->raffle = Raffle::factory()
            ->withNumbers([3, 7], Raffle::RESERVED, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'share_code' => 'moto']);
    }

    private function notify(string $paymentId, string $signature = 'ok', string $gateway = PixOnlyGateway::KEY): TestResponse
    {
        return $this->postJson('/webhooks/'.$gateway.'/owner/'.$this->owner->id, ['payment' => $paymentId], ['X-Fake-Signature' => $signature]);
    }

    private function createPix(): NumberPayment
    {
        $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix')->assertOk();

        return NumberPayment::query()->sole();
    }

    public function test_pix_is_created_in_the_active_gateway_and_recorded_in_the_gateway_columns(): void
    {
        $payment = $this->createPix();

        $this->assertSame(PixOnlyGateway::KEY, $payment->gateway);
        $this->assertSame('pix-'.$payment->id, $payment->gateway_payment_id);
        $this->assertSame('acc-1', $payment->gateway_collector_id);
        $this->assertSame('QR', $payment->qr_code);
        $this->assertNull($payment->mp_payment_id);
        $this->assertNull($payment->mp_collector_id);
    }

    public function test_pix_only_gateway_hides_the_card_checkout_and_refuses_it(): void
    {
        $html = $this->actingAs($this->buyer, 'website')->get('/share/moto')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/window\.__RAFFLE__ = (\{.*\});/', $html, $match));
        $data = json_decode($match[1], true);

        $this->assertSame(url('/checkout/moto/pix'), $data['endpoints']['pix'] ?? null);
        $this->assertNull($data['endpoints']['mercadoPago'] ?? null);

        $this->actingAs($this->buyer, 'website')->get('/getMercadoPagoCheckOut/moto')->assertRedirect('/share/moto');
        $this->assertSame(0, NumberPayment::query()->count());
    }

    public function test_generic_webhook_approves_with_the_status_read_from_the_gateway(): void
    {
        $payment = $this->createPix();
        PixOnlyGateway::$payments['pix-'.$payment->id] = PixOnlyGateway::payment($payment, 'RECEIVED');

        $this->notify('pix-'.$payment->id)->assertOk();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->status);
        $this->assertSame('RECEIVED', $payment->gateway_status);
        $this->assertSame([3, 7], $this->raffle->numbersOfCustomer($this->buyer->id)['paid']);
    }

    public function test_generic_webhook_does_not_approve_below_the_charged_amount(): void
    {
        $payment = $this->createPix();
        PixOnlyGateway::$payments['pix-'.$payment->id] = PixOnlyGateway::payment($payment, 'RECEIVED', 5.0);

        $this->notify('pix-'.$payment->id)->assertOk();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_REJECTED, $payment->status);
        $this->assertSame(NumberPayment::ISSUE_AMOUNT_MISMATCH, $payment->issue);
        $this->assertSame([], $this->raffle->numbersOfCustomer($this->buyer->id)['paid']);
    }

    public function test_generic_webhook_rejects_bad_signature_and_unknown_gateway_without_consulting(): void
    {
        $payment = $this->createPix();
        PixOnlyGateway::$payments['pix-'.$payment->id] = PixOnlyGateway::payment($payment, 'RECEIVED');

        $this->notify('pix-'.$payment->id, 'forged')->assertStatus(401);
        $this->notify('pix-'.$payment->id, 'ok', 'unknown')->assertNotFound();

        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame(0, PixOnlyGateway::$fetches);
    }

    public function test_generic_webhook_answers_503_when_the_gateway_api_fails(): void
    {
        $payment = $this->createPix();
        PixOnlyGateway::$failing = true;

        $this->notify('pix-'.$payment->id)->assertStatus(503);

        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);
    }

    public function test_sync_command_approves_a_pending_payment_of_the_gateway(): void
    {
        $payment = $this->createPix();
        PixOnlyGateway::$payments['pix-'.$payment->id] = PixOnlyGateway::payment($payment, 'RECEIVED');

        $this->artisan('payments:sync-pending')->assertSuccessful();

        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
    }

    public function test_old_payment_is_still_consulted_in_the_gateway_where_it_was_created(): void
    {
        config(['rifa.payment_gateways' => [
            PixOnlyGateway::KEY => PixOnlyGateway::class,
            MercadoPagoGateway::KEY => MercadoPagoGateway::class,
        ]]);
        $this->owner->forceFill(['mp_access_token' => 'OWNER-TOKEN', 'mp_user_id' => '123'])->save();
        $payment = NumberPayment::factory()->create([
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'method' => NumberPayment::METHOD_PIX,
            'numbers' => [3, 7],
            'amount' => 20,
            'mp_payment_id' => '900',
            'mp_status' => 'pending',
            'expires_at' => now()->addMinutes(20),
        ]);
        Http::fake(['api.mercadopago.com/v1/payments/900' => Http::response([
            'id' => 900, 'status' => 'approved', 'status_detail' => 'accredited', 'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => 20, 'currency_id' => 'BRL', 'collector_id' => 123,
        ])]);

        app(NumberPaymentSync::class)->sync($payment);

        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
        $this->assertSame(0, PixOnlyGateway::$fetches);
    }
}

/**
 * Gateway só de Pix, em memória, para exercitar o contrato sem HTTP (status crus no estilo do Asaas).
 */
class PixOnlyGateway implements PaymentGateway
{
    public const KEY = 'pixonly';

    /** @var array<string, GatewayPayment> */
    public static array $payments = [];

    public static bool $failing = false;

    public static int $fetches = 0;

    private bool $lastFailed = false;

    public function __construct(private Customer $owner) {}

    public static function reset(): void
    {
        self::$payments = [];
        self::$failing = false;
        self::$fetches = 0;
    }

    public static function payment(NumberPayment $payment, string $status, ?float $amount = null): GatewayPayment
    {
        return new GatewayPayment(
            id: 'pix-'.$payment->id,
            status: self::mapStatus($status),
            rawStatus: $status,
            statusDetail: null,
            externalReference: $payment->externalReference(),
            amount: $amount ?? $payment->amount,
            currency: 'BRL',
            collectorId: 'acc-1',
        );
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Pix only';
    }

    public function isConnected(): bool
    {
        return true;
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
        return false;
    }

    public function disconnect(): void {}

    public function accountId(): ?string
    {
        return 'acc-1';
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
        self::$payments['pix-'.$payment->id] = self::payment($payment, 'PENDING');

        return new PixCharge('pix-'.$payment->id, GatewayPaymentStatus::Pending, 'QR', 'BASE64', CarbonImmutable::now()->addMinutes(30));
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
        self::$fetches++;
        $this->lastFailed = self::$failing;

        return self::$failing ? null : (self::$payments[$gatewayPaymentId] ?? null);
    }

    public function findByReference(string $externalReference): ?GatewayPayment
    {
        return $this->searchByReference($externalReference)[0] ?? null;
    }

    public function searchByReference(string $externalReference): ?array
    {
        $this->lastFailed = self::$failing;

        return self::$failing ? null : array_values(array_filter(
            self::$payments,
            fn (GatewayPayment $payment): bool => $payment->externalReference === $externalReference,
        ));
    }

    public function cancelPayment(string $gatewayPaymentId): ?GatewayPayment
    {
        return null;
    }

    public function parseWebhook(Request $request): ?string
    {
        if ($request->header('X-Fake-Signature') !== 'ok') {
            throw new InvalidWebhookSignatureException('forged');
        }

        return $request->input('payment');
    }

    public function lastCallFailed(): bool
    {
        return $this->lastFailed;
    }

    public function flagRejectedCredentials(): void {}

    public static function mapStatus(string $status): GatewayPaymentStatus
    {
        return match ($status) {
            'RECEIVED', 'CONFIRMED' => GatewayPaymentStatus::Approved,
            'OVERDUE' => GatewayPaymentStatus::Cancelled,
            'REFUNDED' => GatewayPaymentStatus::Refunded,
            default => GatewayPaymentStatus::Pending,
        };
    }

    public static function rawStatusesFor(GatewayPaymentStatus ...$statuses): array
    {
        return array_values(array_filter(
            ['PENDING', 'RECEIVED', 'CONFIRMED', 'OVERDUE', 'REFUNDED'],
            fn (string $raw): bool => in_array(self::mapStatus($raw), $statuses, true),
        ));
    }
}
