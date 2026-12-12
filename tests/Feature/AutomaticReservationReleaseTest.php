<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use App\Services\NumberPaymentSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Liberação automática da reserva: pagamento automático que termina sem pagar (confirmado pela API) devolve os números;
 * erro de rede, outro pagamento vivo, rifa encerrada e Checkout Pro em análise seguram a reserva.
 * Também cobre a validade configurável do Pix e o bloqueio do Pix com cartão em análise.
 */
class AutomaticReservationReleaseTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    private Customer $buyer;

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        $this->owner = Customer::factory()->withMercadoPago()->create();
        $this->buyer = Customer::factory()->create();
        $this->raffle = Raffle::factory()
            ->withNumbers([3, 7, 9], Raffle::RESERVED, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'share_code' => 'moto']);
    }

    private function payment(array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->pending()->create($attributes + [
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => '555',
            'expires_at' => now()->subMinute(),
        ]);
    }

    /** @return array<string, mixed> */
    private function mpPayment(NumberPayment $payment, array $overrides = []): array
    {
        return $overrides + [
            'id' => 555,
            'status' => 'cancelled',
            'status_detail' => 'expired',
            'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => 20,
            'currency_id' => 'BRL',
            'collector_id' => 123,
        ];
    }

    private function sync(NumberPayment $payment): NumberPayment
    {
        return app(NumberPaymentSync::class)->sync($payment)->fresh();
    }

    private function situation(int $number): ?string
    {
        return $this->raffle->takenNumbers()->where('number', $number)->value('situation');
    }

    public function test_expired_pix_confirmed_by_the_api_releases_only_its_reserved_numbers(): void
    {
        $payment = $this->payment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->mpPayment($payment))]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_EXPIRED, $synced->status);
        $this->assertNotNull($synced->released_at);
        $this->assertNull($this->situation(3));
        $this->assertNull($this->situation(7));
        // Reserva fora do pagamento automático (Pix manual) não muda
        $this->assertSame(Raffle::RESERVED, $this->situation(9));
    }

    public function test_rejected_pix_releases_the_reservation(): void
    {
        $payment = $this->payment(['expires_at' => now()->addMinutes(20)]);
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->mpPayment($payment, ['status' => 'rejected', 'status_detail' => 'cc_rejected_other_reason']))]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_REJECTED, $synced->status);
        $this->assertNull($this->situation(3));
    }

    public function test_api_error_keeps_the_reservation(): void
    {
        $payment = $this->payment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response(['message' => 'down'], 500)]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_PENDING, $synced->status);
        $this->assertNull($synced->released_at);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
        $this->assertSame(Raffle::RESERVED, $this->situation(7));
    }

    public function test_numbers_of_another_live_payment_stay_reserved(): void
    {
        $payment = $this->payment();
        $this->payment(['gateway_payment_id' => '556', 'numbers' => [3], 'amount' => 10, 'expires_at' => now()->addMinutes(20)]);
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->mpPayment($payment))]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_EXPIRED, $synced->status);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
        $this->assertNull($this->situation(7));
    }

    public function test_closed_raffle_keeps_the_reservation(): void
    {
        $this->raffle->update(['status' => Raffle::STATUS_FINISHED]);
        $payment = $this->payment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->mpPayment($payment))]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_EXPIRED, $synced->status);
        $this->assertNull($synced->released_at);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
    }

    public function test_checkout_pro_in_process_keeps_the_reservation(): void
    {
        $payment = $this->payment(['method' => NumberPayment::METHOD_CHECKOUT_PRO, 'gateway_payment_id' => null, 'qr_code' => null, 'checkout_url' => 'https://mp.test/checkout']);
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
            $this->mpPayment($payment, ['status' => 'in_process', 'status_detail' => 'pending_contingency']),
        ]])]);

        $synced = $this->sync($payment);

        $this->assertSame('in_process', $synced->gateway_status);
        $this->assertNull($synced->released_at);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
        $this->assertSame(Raffle::RESERVED, $this->situation(7));
    }

    public function test_rejected_card_keeps_the_reservation_while_the_checkout_link_is_valid(): void
    {
        $payment = $this->payment(['method' => NumberPayment::METHOD_CHECKOUT_PRO, 'gateway_payment_id' => null, 'qr_code' => null, 'checkout_url' => 'https://mp.test/checkout', 'expires_at' => now()->addHours(20)]);
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
            $this->mpPayment($payment, ['status' => 'rejected', 'status_detail' => 'cc_rejected_insufficient_amount']),
        ]])]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_REJECTED, $synced->status);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
    }

    public function test_expired_checkout_pro_without_attempts_releases_the_reservation(): void
    {
        $payment = $this->payment(['method' => NumberPayment::METHOD_CHECKOUT_PRO, 'gateway_payment_id' => null, 'gateway_status' => null, 'qr_code' => null, 'checkout_url' => 'https://mp.test/checkout']);
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => []])]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_EXPIRED, $synced->status);
        $this->assertNull($this->situation(3));
        $this->assertNull($this->situation(7));
    }

    public function test_sync_command_releases_payments_that_ended_without_release(): void
    {
        $payment = $this->payment(['status' => NumberPayment::STATUS_EXPIRED, 'gateway_status' => 'cancelled', 'expires_at' => now()->subHours(3)]);
        $manual = RaffleNumber::query()->where('raffle_id', $this->raffle->id)->where('number', 9)->first();

        $this->artisan('payments:sync-pending')->assertSuccessful();

        $this->assertNotNull($payment->fresh()->released_at);
        $this->assertNull($this->situation(3));
        $this->assertSame(Raffle::RESERVED, $manual->fresh()->situation);
        Http::assertNothingSent();
    }

    public function test_pix_validity_comes_from_the_config_with_a_30_minute_minimum(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments' => Http::response([
            'id' => 777,
            'status' => 'pending',
            'point_of_interaction' => ['transaction_data' => ['qr_code' => 'PIX', 'qr_code_base64' => 'QUJD']],
        ], 201)]);
        Carbon::setTestNow(now()->startOfSecond());

        config(['rifa.pix_reservation_minutes' => 45]);
        $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix')->assertOk();

        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST'
            && (int) round(now()->diffInMinutes(Carbon::parse($request['date_of_expiration']))) === 46);

        NumberPayment::query()->delete();
        config(['rifa.pix_reservation_minutes' => 10]);
        $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix')->assertOk();

        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST'
            && (int) round(now()->diffInMinutes(Carbon::parse($request['date_of_expiration']))) === 31);
    }

    public function test_pix_is_blocked_while_a_card_payment_is_under_review(): void
    {
        $this->payment([
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'gateway_payment_id' => '900',
            'gateway_status' => 'in_process',
            'qr_code' => null,
            'checkout_url' => 'https://mp.test/checkout',
            'expires_at' => now()->addHours(20),
            'checked_at' => now(),
        ]);

        $this->actingAs($this->buyer, 'website')
            ->postJson('/checkout/moto/pix')
            ->assertStatus(409)
            ->assertJson(['code' => 'checkout_in_review', 'message' => __('raffle.pix_blocked_in_review')]);

        $this->assertSame(1, NumberPayment::query()->count());
        Http::assertNothingSent();
    }

    public function test_pix_is_allowed_once_the_card_under_review_is_rejected(): void
    {
        $card = $this->payment([
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'gateway_payment_id' => '900',
            'gateway_status' => 'in_process',
            'qr_code' => null,
            'checkout_url' => 'https://mp.test/checkout',
            'expires_at' => now()->addHours(20),
            'checked_at' => now()->subMinute(),
        ]);
        Http::fake([
            'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
                $this->mpPayment($card, ['id' => 900, 'status' => 'rejected', 'status_detail' => 'cc_rejected_high_risk']),
            ]]),
            'api.mercadopago.com/checkout/preferences/*' => Http::response([]),
            'api.mercadopago.com/v1/payments' => Http::response([
                'id' => 778,
                'status' => 'pending',
                'point_of_interaction' => ['transaction_data' => ['qr_code' => 'PIX', 'qr_code_base64' => 'QUJD']],
            ], 201),
        ]);

        $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix')->assertOk()->assertJsonPath('qr_code', 'PIX');

        $this->assertSame(NumberPayment::STATUS_REJECTED, $card->fresh()->status);
    }
}
