<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\NumberPaymentSync;
use App\Services\RaffleNumbers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Checkout Pro em análise no Mercado Pago (in_process/authorized/pending): não vence localmente pela validade do link,
 * segura os números e é reconsultado pelo comando (com intervalo e teto) até o status final. Também cobre a escolha da
 * tentativa mais relevante do mesmo link (uma recusa nova não esconde um cartão em análise) e a aprovação depois do estorno.
 */
class CheckoutProInReviewTest extends TestCase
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
            ->withNumbers([3, 7], Raffle::RESERVED, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'share_code' => 'moto']);
    }

    private function checkoutPro(array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->pending()->create($attributes + [
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => '701',
            'gateway_status' => 'in_process',
            'qr_code' => null,
            'checkout_url' => 'https://mp.test/checkout',
            'expires_at' => now()->subHours(3),
        ]);
    }

    /** @return array<string, mixed> */
    private function attempt(NumberPayment $payment, int $id, string $status, string $detail = ''): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'status_detail' => $detail,
            'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => 20,
            'currency_id' => 'BRL',
            'collector_id' => 123,
        ];
    }

    private function situation(int $number): ?string
    {
        return $this->raffle->takenNumbers()->where('number', $number)->value('situation');
    }

    public function test_card_in_review_stays_pending_after_the_link_expires_and_keeps_the_numbers_locked(): void
    {
        $payment = $this->checkoutPro();
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
            $this->attempt($payment, 701, 'in_process', 'pending_contingency'),
        ]])]);

        $synced = app(NumberPaymentSync::class)->sync($payment)->fresh();

        $this->assertSame(NumberPayment::STATUS_PENDING, $synced->status);
        $this->assertTrue($synced->isInReview());
        $this->assertNull($synced->released_at);
        $this->assertSame([3, 7], app(RaffleNumbers::class)->lockedNumbers($this->raffle, $this->buyer->id));
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
    }

    public function test_command_keeps_checking_the_card_in_review_until_it_is_approved(): void
    {
        $payment = $this->checkoutPro();
        Http::fakeSequence('api.mercadopago.com/v1/payments/search*')
            ->push(['results' => [$this->attempt($payment, 701, 'in_process', 'pending_review_manual')]])
            ->push(['results' => [$this->attempt($payment, 701, 'approved', 'accredited')]]);

        $this->artisan('payments:sync-pending')->assertSuccessful();
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);

        // Consultado há pouco: a próxima execução não chama a API de novo
        $this->artisan('payments:sync-pending')->assertSuccessful();
        Http::assertSentCount(1);

        $this->travel(31)->minutes();
        $this->artisan('payments:sync-pending')->assertSuccessful();

        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(7));
    }

    public function test_card_in_review_past_the_ceiling_expires_without_releasing_the_numbers(): void
    {
        $payment = $this->checkoutPro();
        $payment->forceFill(['created_at' => now()->subDays(NumberPayment::IN_REVIEW_MAX_DAYS + 1)])->save();
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
            $this->attempt($payment, 701, 'in_process'),
        ]])]);

        $this->artisan('payments:sync-pending')->assertSuccessful();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_EXPIRED, $payment->status);
        $this->assertNull($payment->released_at);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
    }

    public function test_payment_expired_locally_while_in_review_goes_back_to_pending(): void
    {
        $payment = $this->checkoutPro(['status' => NumberPayment::STATUS_EXPIRED, 'expires_at' => now()->subDay()]);
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
            $this->attempt($payment, 701, 'in_process'),
        ]])]);

        $this->artisan('payments:sync-pending')->assertSuccessful();

        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
    }

    public function test_newer_rejected_attempt_does_not_hide_a_card_in_review(): void
    {
        $payment = $this->checkoutPro(['gateway_status' => null, 'gateway_payment_id' => null, 'expires_at' => now()->addHours(20)]);
        Http::fake([
            'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
                $this->attempt($payment, 702, 'rejected', 'cc_rejected_insufficient_amount'),
                $this->attempt($payment, 701, 'in_process', 'pending_contingency'),
            ]]),
            'api.mercadopago.com/v1/payments/702' => Http::response($this->attempt($payment, 702, 'rejected', 'cc_rejected_insufficient_amount')),
        ]);

        $synced = app(NumberPaymentSync::class)->handleNotification($this->owner, '702');

        $this->assertSame(NumberPayment::STATUS_PENDING, $synced->status);
        $this->assertSame('in_process', $synced->gateway_status);
        $this->assertSame('701', $synced->gateway_payment_id);
    }

    public function test_rejected_checkout_pro_is_checked_by_the_command_while_the_link_is_valid(): void
    {
        $payment = $this->checkoutPro(['status' => NumberPayment::STATUS_REJECTED, 'gateway_status' => 'rejected', 'expires_at' => now()->addHours(20)]);
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
            $this->attempt($payment, 702, 'approved', 'accredited'),
            $this->attempt($payment, 701, 'rejected'),
        ]])]);

        $this->artisan('payments:sync-pending')->assertSuccessful();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->status);
        $this->assertSame('702', $payment->gateway_payment_id);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
    }

    public function test_new_approved_attempt_after_a_refund_is_applied(): void
    {
        $payment = NumberPayment::factory()->refunded()->create([
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => '701',
            'qr_code' => null,
        ]);
        Http::fake(['api.mercadopago.com/v1/payments/702' => Http::response($this->attempt($payment, 702, 'approved', 'accredited'))]);

        $synced = app(NumberPaymentSync::class)->handleNotification($this->owner, '702');

        $this->assertSame(NumberPayment::STATUS_APPROVED, $synced->status);
        $this->assertSame('702', $synced->gateway_payment_id);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
    }
}
