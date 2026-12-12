<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\MercadoPagoGateway;
use App\Services\Gateways\PaymentGateways;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Contrato comum dos gateways (etapa 1 de .claude/gateways): registro e adaptador do Mercado Pago.
 */
class PaymentGatewaysTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        $this->owner = Customer::factory()->create(['mp_access_token' => 'OWNER-TOKEN', 'mp_user_id' => '123']);
    }

    private function gateway(): MercadoPagoGateway
    {
        return new MercadoPagoGateway($this->owner);
    }

    public function test_registry_returns_the_connected_gateway_of_the_owner(): void
    {
        $gateways = new PaymentGateways;

        $this->assertInstanceOf(MercadoPagoGateway::class, $gateways->forOwner($this->owner));
        $this->assertNull($gateways->forOwner(Customer::factory()->create()));
        $this->assertNull($gateways->forOwner(null));
        $this->assertSame('mercadopago', $gateways->get('mercadopago', $this->owner)->key());
    }

    public function test_registry_rejects_unknown_gateway(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new PaymentGateways)->get('desconhecido', $this->owner);
    }

    public function test_pix_is_created_with_the_owner_token_and_translated(): void
    {
        $buyer = Customer::factory()->create(['name' => 'Maria Souza']);
        $raffle = Raffle::factory()->create(['customer_id' => $this->owner->id, 'number_price' => 10]);
        $payment = NumberPayment::factory()->create(['raffle_id' => $raffle->id, 'customer_id' => $buyer->id, 'numbers' => [3, 7], 'amount' => 20]);

        Http::fake(['api.mercadopago.com/v1/payments' => Http::response([
            'id' => 555,
            'status' => 'pending',
            'date_of_expiration' => '2026-11-29T12:00:00.000-03:00',
            'point_of_interaction' => ['transaction_data' => ['qr_code' => 'PIX-DO-DONO', 'qr_code_base64' => 'QUJD']],
        ])]);

        $pix = $this->gateway()->createPix($payment, $raffle, $buyer);

        $this->assertNotNull($pix);
        $this->assertSame('555', $pix->id);
        $this->assertSame(GatewayPaymentStatus::Pending, $pix->status);
        $this->assertSame('PIX-DO-DONO', $pix->qrCode);
        $this->assertSame('QUJD', $pix->qrCodeBase64);
        $this->assertSame('2026-11-29T15:00:00+00:00', $pix->expiresAt?->utc()->toIso8601String());
        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer OWNER-TOKEN')
            && $request['external_reference'] === 'np:'.$payment->id);
    }

    public function test_pix_failure_returns_null_and_is_reported_as_failure(): void
    {
        $raffle = Raffle::factory()->create(['customer_id' => $this->owner->id]);
        $payment = NumberPayment::factory()->create(['raffle_id' => $raffle->id, 'customer_id' => $this->owner->id]);
        Http::fake(['api.mercadopago.com/v1/payments' => Http::response(['message' => 'erro'], 500)]);

        $gateway = $this->gateway();

        $this->assertNull($gateway->createPix($payment, $raffle, $this->owner));
        $this->assertTrue($gateway->lastCallFailed());
    }

    public function test_payment_is_fetched_and_translated(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response([
            'id' => 555, 'status' => 'approved', 'status_detail' => 'accredited', 'external_reference' => 'np:9',
            'transaction_amount' => 20, 'currency_id' => 'BRL', 'collector_id' => 123,
        ])]);

        $gateway = $this->gateway();
        $payment = $gateway->fetchPayment('555');

        $this->assertNotNull($payment);
        $this->assertTrue($payment->isApproved());
        $this->assertSame('approved', $payment->rawStatus);
        $this->assertSame('accredited', $payment->statusDetail);
        $this->assertSame('np:9', $payment->externalReference);
        $this->assertSame(20.0, $payment->amount);
        $this->assertSame('BRL', $payment->currency);
        $this->assertSame('123', $payment->collectorId);
        $this->assertFalse($gateway->lastCallFailed());
    }

    public function test_not_found_is_not_a_failure_but_server_error_is(): void
    {
        Http::fake([
            'api.mercadopago.com/v1/payments/404' => Http::response([], 404),
            'api.mercadopago.com/v1/payments/500' => Http::response([], 500),
        ]);

        $gateway = $this->gateway();

        $this->assertNull($gateway->fetchPayment('404'));
        $this->assertFalse($gateway->lastCallFailed());

        $this->assertNull($gateway->fetchPayment('500'));
        $this->assertTrue($gateway->lastCallFailed());
    }

    public function test_search_by_reference_picks_the_most_relevant_attempt(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::sequence()
            ->push(['results' => [
                ['id' => 2, 'status' => 'rejected', 'external_reference' => 'np:9'],
                ['id' => 1, 'status' => 'approved', 'external_reference' => 'np:9'],
            ]])
            ->push(['results' => []]),
        ]);

        $gateway = $this->gateway();

        $this->assertSame('1', $gateway->findByReference('np:9')?->id);
        $this->assertNull($gateway->findByReference('np:9'));
        $this->assertFalse($gateway->lastCallFailed());
    }

    public function test_cancel_reports_whether_the_payment_was_cancelled(): void
    {
        Http::fake([
            'api.mercadopago.com/v1/payments/1' => Http::response(['id' => 1, 'status' => 'cancelled']),
            'api.mercadopago.com/v1/payments/2' => Http::response(['message' => 'já pago'], 400),
        ]);

        $this->assertSame(GatewayPaymentStatus::Cancelled, $this->gateway()->cancelPayment('1')?->status);
        $this->assertNull($this->gateway()->cancelPayment('2'));
    }

    public function test_mercado_pago_statuses_map_to_common_statuses(): void
    {
        $this->assertSame(GatewayPaymentStatus::InReview, MercadoPagoGateway::mapStatus('in_mediation'));
        $this->assertSame(GatewayPaymentStatus::InReview, MercadoPagoGateway::mapStatus('in_process'));
        $this->assertSame(GatewayPaymentStatus::ChargedBack, MercadoPagoGateway::mapStatus('charged_back'));
        $this->assertSame(GatewayPaymentStatus::Pending, MercadoPagoGateway::mapStatus('algo_novo'));
        $this->assertTrue(GatewayPaymentStatus::Refunded->reversesApproval());
        $this->assertGreaterThan(GatewayPaymentStatus::Refunded->rank(), GatewayPaymentStatus::Approved->rank());
    }
}
