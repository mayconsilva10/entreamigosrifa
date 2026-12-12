<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\NumberPaymentSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Núcleo da baixa automática: só a API decide, erro de rede não muda nada e as ocorrências ficam gravadas.
 */
class NumberPaymentSyncTest extends TestCase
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
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10]);
    }

    private function payment(array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->pending()->create($attributes + [
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => '555',
        ]);
    }

    /** @return array<string, mixed> */
    private function mpPayment(NumberPayment $payment, array $overrides = []): array
    {
        return $overrides + [
            'id' => (int) $payment->gateway_payment_id,
            'status' => 'approved',
            'status_detail' => 'accredited',
            'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => 20,
            'currency_id' => 'BRL',
            'collector_id' => 123,
        ];
    }

    private function fakeApi(NumberPayment $payment, array $overrides = [], int $status = 200): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/'.$payment->gateway_payment_id => Http::response($this->mpPayment($payment, $overrides), $status)]);
    }

    /** Aprovado na primeira consulta e com outro status na segunda. */
    private function fakeApprovedThen(NumberPayment $payment, array $overrides): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/'.$payment->gateway_payment_id => Http::sequence()
            ->push($this->mpPayment($payment))
            ->push($this->mpPayment($payment, $overrides))]);
    }

    private function sync(NumberPayment $payment): NumberPayment
    {
        return app(NumberPaymentSync::class)->sync($payment)->fresh();
    }

    private function situation(int $number): ?string
    {
        return $this->raffle->takenNumbers()->where('number', $number)->value('situation');
    }

    public function test_payment_received_by_another_account_is_not_applied(): void
    {
        $payment = $this->payment();
        $this->fakeApi($payment, ['collector_id' => 999]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_PENDING, $synced->status);
        $this->assertSame('pending', $synced->gateway_status);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
    }

    public function test_payment_in_another_currency_is_not_applied(): void
    {
        $payment = $this->payment();
        $this->fakeApi($payment, ['currency_id' => 'USD']);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_REJECTED, $synced->status);
        $this->assertSame(NumberPayment::ISSUE_AMOUNT_MISMATCH, $synced->issue);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
    }

    public function test_underpaid_payment_is_rejected_with_an_issue(): void
    {
        $payment = $this->payment();
        $this->fakeApi($payment, ['transaction_amount' => 19.5]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_REJECTED, $synced->status);
        $this->assertSame(NumberPayment::ISSUE_AMOUNT_MISMATCH, $synced->issue);
        $this->assertSame('approved', $synced->gateway_status);
        $this->assertSame(Raffle::RESERVED, $this->situation(7));
    }

    public function test_api_error_does_not_expire_or_reject_the_payment(): void
    {
        $payment = $this->payment(['expires_at' => now()->subMinutes(5)]);
        $this->fakeApi($payment, ['message' => 'internal error'], 500);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_PENDING, $synced->status);
        $this->assertSame('pending', $synced->gateway_status);
    }

    public function test_approval_saves_mercado_pago_status_and_confirms_numbers(): void
    {
        $payment = $this->payment();
        $this->fakeApi($payment);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_APPROVED, $synced->status);
        $this->assertSame('approved', $synced->gateway_status);
        $this->assertSame('accredited', $synced->gateway_status_detail);
        $this->assertFalse($synced->hasIssue());
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
    }

    public function test_refund_after_approval_releases_the_numbers(): void
    {
        $payment = $this->payment();
        $this->fakeApprovedThen($payment, ['status' => 'refunded', 'status_detail' => 'refunded']);
        $this->sync($payment);

        $synced = $this->sync($payment->fresh());

        $this->assertSame(NumberPayment::STATUS_REFUNDED, $synced->status);
        $this->assertSame(NumberPayment::ISSUE_REFUNDED_AFTER_APPROVAL, $synced->issue);
        $this->assertSame([3, 7], $synced->issue_numbers);
        $this->assertNotNull($synced->refunded_at);
        $this->assertNull($this->situation(3));
        $this->assertNull($this->situation(7));
    }

    public function test_chargeback_after_the_draw_only_records_the_issue(): void
    {
        $payment = $this->payment();
        $this->fakeApprovedThen($payment, ['status' => 'charged_back']);
        $this->sync($payment);
        $this->raffle->update(['status' => Raffle::STATUS_FINISHED]);

        $synced = $this->sync($payment->fresh());

        $this->assertSame(NumberPayment::STATUS_REFUNDED, $synced->status);
        $this->assertSame(NumberPayment::ISSUE_CHARGEBACK, $synced->issue);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(7));
    }

    public function test_approval_with_closed_raffle_does_not_confirm_numbers(): void
    {
        $this->raffle->update(['status' => Raffle::STATUS_FINISHED]);
        $payment = $this->payment();
        $this->fakeApi($payment);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_APPROVED, $synced->status);
        $this->assertSame(NumberPayment::ISSUE_RAFFLE_CLOSED, $synced->issue);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
    }

    public function test_numbers_taken_by_another_buyer_are_persisted_as_an_issue(): void
    {
        $other = Customer::factory()->create();
        $this->raffle->takenNumbers()->where('number', 7)->update(['customer_id' => $other->id, 'situation' => Raffle::UNAVAILABLE]);
        $payment = $this->payment();
        $this->fakeApi($payment);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_APPROVED, $synced->status);
        $this->assertSame(NumberPayment::ISSUE_NUMBERS_TAKEN, $synced->issue);
        $this->assertSame([7], $synced->issue_numbers);
        $this->assertSame(1, NumberPayment::query()->withIssue()->count());
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
    }

    public function test_superseded_payment_paid_later_is_applied_and_flagged_as_duplicate(): void
    {
        NumberPayment::factory()->approved()->create([
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'gateway_payment_id' => '444',
        ]);
        $old = $this->payment(['status' => NumberPayment::STATUS_SUPERSEDED]);
        $this->fakeApi($old);

        $synced = $this->sync($old);

        $this->assertSame(NumberPayment::STATUS_APPROVED, $synced->status);
        $this->assertSame(NumberPayment::ISSUE_DUPLICATE, $synced->issue);
        $this->assertSame([3, 7], $synced->issue_numbers);
    }

    public function test_superseded_payment_paid_later_confirms_its_numbers(): void
    {
        $old = $this->payment(['status' => NumberPayment::STATUS_SUPERSEDED]);
        $this->fakeApi($old);

        $synced = $this->sync($old);

        $this->assertSame(NumberPayment::STATUS_APPROVED, $synced->status);
        $this->assertFalse($synced->hasIssue());
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
    }
}
