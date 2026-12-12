<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Nunca cobrar em dobro: um pagamento vivo por comprador e rifa, cobranças substituídas canceladas no Mercado Pago
 * e pagamentos feitos tarde (ou substituídos) ainda aplicados pelo comando agendado.
 */
class NoDoubleChargeTest extends TestCase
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
        $this->buyer = Customer::factory()->create(['name' => 'Maria Souza']);
        $this->raffle = Raffle::factory()
            ->withNumbers([3, 7], Raffle::RESERVED, $this->buyer->id)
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
        ]);
    }

    /** @return array<string, mixed> */
    private function mpPayment(NumberPayment $payment, int $mpId, array $overrides = []): array
    {
        return $overrides + [
            'id' => $mpId,
            'status' => 'approved',
            'status_detail' => 'accredited',
            'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => $payment->amount,
            'currency_id' => 'BRL',
            'collector_id' => 123,
        ];
    }

    /** @return array<string, mixed> */
    private function newPix(int $mpId = 556): array
    {
        return [
            'id' => $mpId,
            'status' => 'pending',
            'date_of_expiration' => now()->addMinutes(31)->toIso8601String(),
            'point_of_interaction' => ['transaction_data' => ['qr_code' => 'PIX-NOVO', 'qr_code_base64' => 'QUJD']],
        ];
    }

    private function reserve(int $number): void
    {
        RaffleNumber::query()->create([
            'raffle_id' => $this->raffle->id,
            'number' => $number,
            'situation' => Raffle::RESERVED,
            'customer_id' => $this->buyer->id,
            'reserved_at' => now(),
        ]);
    }

    private function situation(int $number): ?string
    {
        return $this->raffle->takenNumbers()->where('number', $number)->value('situation');
    }

    private function postPix(): TestResponse
    {
        return $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix');
    }

    public function test_repeated_click_while_a_pix_is_being_created_does_not_create_another_charge(): void
    {
        config(['rifa.checkout_lock_wait_seconds' => 0]);
        Http::fake();
        $lock = Cache::lock('np:'.$this->raffle->id.':'.$this->buyer->id, 30);
        $lock->get();

        $this->postPix()->assertStatus(409)->assertJson(['message' => __('raffle.payment_in_progress')]);

        $lock->release();
        $this->assertDatabaseCount('number_payments', 0);
        Http::assertNothingSent();
    }

    public function test_pix_uses_a_deterministic_idempotency_key(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments' => Http::response($this->newPix())]);

        $this->postPix()->assertOk();
        $this->postPix()->assertOk();

        $payment = NumberPayment::query()->sole();
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('X-Idempotency-Key', 'np:'.$payment->id));
    }

    public function test_changing_numbers_cancels_the_previous_pix_at_mercado_pago(): void
    {
        $old = $this->payment();
        $this->reserve(9);
        Http::fake([
            'api.mercadopago.com/v1/payments/555' => Http::response($this->mpPayment($old, 555, ['status' => 'cancelled', 'status_detail' => 'by_collector'])),
            'api.mercadopago.com/v1/payments' => Http::response($this->newPix()),
        ]);

        $this->postPix()->assertOk()->assertJson(['numbers' => [3, 7, 9], 'qr_code' => 'PIX-NOVO']);

        $old->refresh();
        $this->assertSame(NumberPayment::STATUS_SUPERSEDED, $old->status);
        $this->assertSame('cancelled', $old->gateway_status);
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/v1/payments/555')
            && $request['status'] === 'cancelled');

        $new = NumberPayment::query()->pending()->sole();
        $this->assertSame([3, 7, 9], $new->numbers);
        $this->assertSame(30.0, $new->amount);
    }

    public function test_previous_pix_already_paid_is_applied_before_charging_the_remaining_numbers(): void
    {
        $old = $this->payment();
        $this->reserve(9);
        Http::fake([
            'api.mercadopago.com/v1/payments/555' => function (HttpRequest $request) use ($old) {
                return $request->method() === 'PUT'
                    ? Http::response(['message' => 'Payment already approved'], 400)
                    : Http::response($this->mpPayment($old, 555));
            },
            'api.mercadopago.com/v1/payments' => Http::response($this->newPix()),
        ]);

        $this->postPix()->assertOk()->assertJson(['numbers' => [9]]);

        $this->assertSame(NumberPayment::STATUS_APPROVED, $old->fresh()->status);
        $this->assertNull($old->fresh()->issue);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
        $this->assertSame(10.0, NumberPayment::query()->pending()->sole()->amount);
    }

    public function test_no_new_pix_when_the_previous_one_already_paid_every_number(): void
    {
        // Perto de vencer: não é reaproveitado, então seria substituído por um novo Pix
        $old = $this->payment(['expires_at' => now()->addMinute()]);
        Http::fake([
            'api.mercadopago.com/v1/payments/555' => function (HttpRequest $request) use ($old) {
                return $request->method() === 'PUT'
                    ? Http::response(['message' => 'Payment already approved'], 400)
                    : Http::response($this->mpPayment($old, 555));
            },
            'api.mercadopago.com/v1/payments' => Http::response($this->newPix()),
        ]);

        $this->postPix()->assertStatus(409)->assertJson(['message' => __('raffle.payment_already_confirmed')]);

        $this->assertSame(NumberPayment::STATUS_APPROVED, $old->fresh()->status);
        $this->assertDatabaseCount('number_payments', 1);
    }

    public function test_pix_is_only_offered_for_active_raffles_in_brl(): void
    {
        Http::fake();
        $this->raffle->update(['currency' => 'USD']);
        $this->postPix()->assertNotFound();

        $this->raffle->update(['currency' => 'BRL', 'status' => Raffle::STATUS_FINISHED]);
        $this->postPix()->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_checkout_pro_preference_expires_and_is_reused_for_the_same_numbers(): void
    {
        Http::fake(['api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'PREF-1', 'init_point' => 'https://mp.test/pay'])]);

        $this->actingAs($this->buyer, 'website')->get('/getMercadoPagoCheckOut/moto')->assertRedirect('https://mp.test/pay');
        $this->actingAs($this->buyer, 'website')->get('/getMercadoPagoCheckOut/moto')->assertRedirect('https://mp.test/pay');

        $payment = NumberPayment::query()->sole();
        $this->assertSame('PREF-1', $payment->gateway_reference_id);
        $this->assertSame('https://mp.test/pay', $payment->checkout_url);
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => $request['expires'] === true
            && $request['expiration_date_to'] === $payment->expires_at->format('Y-m-d\TH:i:s.vP')
            && $request->hasHeader('X-Idempotency-Key', 'np:'.$payment->id));
    }

    public function test_new_checkout_pro_expires_the_previous_preference(): void
    {
        $old = $this->payment([
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'gateway_payment_id' => null,
            'gateway_reference_id' => 'PREF-1',
            'checkout_url' => 'https://mp.test/old',
            'numbers' => [3],
            'amount' => 10,
            'expires_at' => now()->addHours(20),
        ]);
        Http::fake([
            'api.mercadopago.com/checkout/preferences/PREF-1' => Http::response(['id' => 'PREF-1']),
            'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => []]),
            'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'PREF-2', 'init_point' => 'https://mp.test/new']),
        ]);

        $this->actingAs($this->buyer, 'website')->get('/getMercadoPagoCheckOut/moto')->assertRedirect('https://mp.test/new');

        $old->refresh();
        $this->assertSame(NumberPayment::STATUS_SUPERSEDED, $old->status);
        $this->assertTrue($old->expires_at->lte(now()));
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/checkout/preferences/PREF-1')
            && $request['expires'] === true);
        $this->assertSame('PREF-2', NumberPayment::query()->pending()->sole()->gateway_reference_id);
    }

    public function test_approval_cancels_the_other_pending_charges_of_the_buyer(): void
    {
        $pix = $this->payment();
        $checkout = $this->payment([
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'gateway_payment_id' => null,
            'gateway_reference_id' => 'PREF-1',
            'expires_at' => now()->addHours(20),
        ]);
        Http::fake([
            'api.mercadopago.com/v1/payments/555' => Http::response($this->mpPayment($pix, 555)),
            'api.mercadopago.com/checkout/preferences/PREF-1' => Http::response(['id' => 'PREF-1']),
            'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => []]),
        ]);

        $this->postJson('/webhooks/mercadopago/owner/'.$this->owner->id, ['type' => 'payment', 'data' => ['id' => '555']])->assertOk();

        $this->assertSame(NumberPayment::STATUS_APPROVED, $pix->fresh()->status);
        $this->assertSame(NumberPayment::STATUS_SUPERSEDED, $checkout->fresh()->status);
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/checkout/preferences/PREF-1'));
    }

    public function test_sync_command_applies_a_superseded_pix_paid_later_and_flags_the_duplicate(): void
    {
        $paid = $this->payment(['gateway_payment_id' => '555']);
        $paid->forceFill(['status' => NumberPayment::STATUS_APPROVED, 'paid_at' => now()])->save();
        $this->raffle->takenNumbers()->whereIn('number', [3, 7])->update(['situation' => Raffle::UNAVAILABLE]);

        $superseded = $this->payment(['gateway_payment_id' => '556', 'status' => NumberPayment::STATUS_SUPERSEDED]);
        $cancelled = $this->payment(['gateway_payment_id' => '557', 'status' => NumberPayment::STATUS_SUPERSEDED, 'gateway_status' => 'cancelled']);
        Http::fake(['api.mercadopago.com/v1/payments/556' => Http::response($this->mpPayment($superseded, 556))]);

        $this->artisan('payments:sync-pending')->assertSuccessful();

        $superseded->refresh();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $superseded->status);
        $this->assertSame(NumberPayment::ISSUE_DUPLICATE, $superseded->issue);
        $this->assertSame([3, 7], $superseded->issue_numbers);
        $this->assertSame(NumberPayment::STATUS_SUPERSEDED, $cancelled->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_sync_command_checks_overdue_pending_payments_before_expiring_them(): void
    {
        $overdue = ['expires_at' => now()->subHours(3), 'numbers' => [50], 'amount' => 10];
        $unanswered = $this->payment(['gateway_payment_id' => '601', 'customer_id' => Customer::factory()->create()->id] + $overdue);
        $stillPending = $this->payment(['gateway_payment_id' => '602', 'customer_id' => Customer::factory()->create()->id] + $overdue);
        $paidLate = $this->payment(['gateway_payment_id' => '603', 'expires_at' => now()->subHours(3)]);
        $outOfBudget = $this->payment(['gateway_payment_id' => '604', 'customer_id' => Customer::factory()->create()->id, 'checked_at' => now()] + $overdue);
        Http::fake([
            'api.mercadopago.com/v1/payments/601' => Http::response(['message' => 'down'], 500),
            'api.mercadopago.com/v1/payments/602' => Http::response($this->mpPayment($stillPending, 602, ['status' => 'cancelled', 'status_detail' => 'expired'])),
            'api.mercadopago.com/v1/payments/603' => Http::response($this->mpPayment($paidLate, 603)),
            'api.mercadopago.com/v1/payments/604' => Http::response($this->mpPayment($outOfBudget, 604)),
        ]);

        $this->artisan('payments:sync-pending', ['--limit' => 3])->assertSuccessful();

        $this->assertSame(NumberPayment::STATUS_PENDING, $unanswered->fresh()->status);
        $this->assertSame(NumberPayment::STATUS_EXPIRED, $stillPending->fresh()->status);
        $this->assertSame(NumberPayment::STATUS_APPROVED, $paidLate->fresh()->status);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
        $this->assertSame(NumberPayment::STATUS_PENDING, $outOfBudget->fresh()->status);
        Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/v1/payments/604'));
    }
}
