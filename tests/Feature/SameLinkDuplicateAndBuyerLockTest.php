<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\AdminRafflePayments;
use App\Services\NumberPaymentSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Link do Checkout Pro pago uma vez só (preferência expirada na baixa, com nova tentativa pelo comando), segunda
 * aprovação no mesmo link como ocorrência duplicate, teto e rodízio nas consultas do comando e trava do comprador
 * no webhook e no comando.
 */
class SameLinkDuplicateAndBuyerLockTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    private Customer $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['rifa.checkout_lock_wait_seconds' => 0]);

        $this->owner = Customer::factory()->withMercadoPago()->create();
        $this->buyer = Customer::factory()->create();
    }

    private function raffle(string $situation = Raffle::RESERVED): Raffle
    {
        return Raffle::factory()
            ->withNumbers([3, 7], $situation, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'share_code' => 'moto']);
    }

    private function checkoutPro(Raffle $raffle, array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->create($attributes + [
            'raffle_id' => $raffle->id,
            'customer_id' => $this->buyer->id,
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => null,
            'gateway_reference_id' => 'pref-1',
            'gateway_status' => null,
            'qr_code' => null,
            'checkout_url' => 'https://mp.test/checkout',
            'expires_at' => now()->addHours(2),
        ]);
    }

    /** @return array<string, mixed> */
    private function attempt(NumberPayment $payment, int $id, string $status = 'approved'): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'status_detail' => $status === 'approved' ? 'accredited' : '',
            'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => 20,
            'currency_id' => 'BRL',
            'collector_id' => 123,
        ];
    }

    private function notify(string $mpPaymentId): TestResponse
    {
        return $this->postJson(
            '/webhooks/mercadopago/owner/'.$this->owner->id.'?data.id='.$mpPaymentId.'&type=payment',
            ['type' => 'payment', 'data' => ['id' => $mpPaymentId]],
        );
    }

    private function situation(Raffle $raffle, int $number): ?string
    {
        return $raffle->takenNumbers()->where('number', $number)->value('situation');
    }

    private function holdBuyerLock(Raffle $raffle): void
    {
        Cache::lock(NumberPayment::buyerLockKey($raffle->id, $this->buyer->id), 30)->get();
    }

    private function releaseBuyerLock(Raffle $raffle): void
    {
        Cache::lock(NumberPayment::buyerLockKey($raffle->id, $this->buyer->id))->forceRelease();
    }

    public function test_second_approval_on_the_same_link_becomes_a_duplicate_issue_without_touching_the_numbers(): void
    {
        $raffle = $this->raffle(Raffle::UNAVAILABLE);
        $payment = $this->checkoutPro($raffle, [
            'status' => NumberPayment::STATUS_APPROVED,
            'gateway_status' => 'approved',
            'gateway_payment_id' => '701',
            'paid_at' => now()->subHour(),
            'preference_expired_at' => now()->subHour(),
        ]);
        Http::fake([
            'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
                $this->attempt($payment, 702),
                $this->attempt($payment, 701),
            ]]),
            'api.mercadopago.com/v1/payments/702' => Http::response($this->attempt($payment, 702)),
        ]);

        $this->notify('702')->assertOk();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->status);
        $this->assertSame('701', $payment->gateway_payment_id);
        $this->assertSame(['702'], $payment->gateway_duplicate_payment_ids);
        $this->assertSame(NumberPayment::ISSUE_DUPLICATE, $payment->issue);
        $this->assertTrue($payment->hasOpenIssue());
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation($raffle, 3));
        $this->assertSame(2, $raffle->takenNumbers()->where('customer_id', $this->buyer->id)->count());

        $text = app(AdminRafflePayments::class)->issueText($raffle, $payment->load('customer'));
        $this->assertStringContainsString('702', $text);
        $this->assertStringContainsString('mesmo link', $text);
    }

    public function test_repeated_notification_of_the_same_extra_payment_neither_duplicates_nor_reopens_but_a_new_one_does(): void
    {
        $raffle = $this->raffle(Raffle::UNAVAILABLE);
        $payment = $this->checkoutPro($raffle, [
            'status' => NumberPayment::STATUS_APPROVED,
            'gateway_status' => 'approved',
            'gateway_payment_id' => '701',
            'paid_at' => now()->subHour(),
            'preference_expired_at' => now()->subHour(),
        ]);
        Http::fake([
            'api.mercadopago.com/v1/payments/search*' => Http::sequence()
                ->push(['results' => [$this->attempt($payment, 702), $this->attempt($payment, 701)]])
                ->push(['results' => [$this->attempt($payment, 702), $this->attempt($payment, 701)]])
                ->push(['results' => [$this->attempt($payment, 703), $this->attempt($payment, 702), $this->attempt($payment, 701)]]),
            'api.mercadopago.com/v1/payments/702' => Http::response($this->attempt($payment, 702)),
            'api.mercadopago.com/v1/payments/703' => Http::response($this->attempt($payment, 703)),
        ]);

        $this->notify('702')->assertOk();
        $payment->refresh();
        $payment->resolveIssue($this->owner->id);
        $payment->save();

        $this->notify('702')->assertOk();
        $payment->refresh();
        $this->assertSame(['702'], $payment->gateway_duplicate_payment_ids);
        $this->assertFalse($payment->hasOpenIssue());

        $this->notify('703')->assertOk();
        $payment->refresh();
        $this->assertSame(['702', '703'], $payment->gateway_duplicate_payment_ids);
        $this->assertTrue($payment->hasOpenIssue());
        $this->assertSame('701', $payment->gateway_payment_id);
    }

    public function test_refund_of_the_extra_payment_does_not_undo_the_approval(): void
    {
        $raffle = $this->raffle(Raffle::UNAVAILABLE);
        $payment = $this->checkoutPro($raffle, [
            'status' => NumberPayment::STATUS_APPROVED,
            'gateway_status' => 'approved',
            'gateway_payment_id' => '701',
            'paid_at' => now()->subHour(),
            'preference_expired_at' => now()->subHour(),
            'gateway_duplicate_payment_ids' => ['702'],
            'issue' => NumberPayment::ISSUE_DUPLICATE,
        ]);
        // A busca falha: só a tentativa notificada (a repetida, estornada pelo dono) é conhecida
        Http::fake([
            'api.mercadopago.com/v1/payments/search*' => Http::response(['message' => 'internal'], 500),
            'api.mercadopago.com/v1/payments/702' => Http::response($this->attempt($payment, 702, 'refunded')),
        ]);

        $this->notify('702')->assertOk();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->status);
        $this->assertSame('approved', $payment->gateway_status);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation($raffle, 7));
    }

    public function test_search_with_two_approvals_on_the_same_link_confirms_once_and_flags_the_other(): void
    {
        $raffle = $this->raffle();
        $payment = $this->checkoutPro($raffle);
        Http::fake([
            'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
                $this->attempt($payment, 702),
                $this->attempt($payment, 700, 'rejected'),
                $this->attempt($payment, 701),
            ]]),
            'api.mercadopago.com/checkout/preferences/pref-1' => Http::response(['id' => 'pref-1']),
        ]);

        $this->artisan('payments:sync-pending')->assertSuccessful();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->status);
        $this->assertSame('702', $payment->gateway_payment_id);
        $this->assertSame(['701'], $payment->gateway_duplicate_payment_ids);
        $this->assertSame(NumberPayment::ISSUE_DUPLICATE, $payment->issue);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation($raffle, 3));
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation($raffle, 7));
        $this->assertNotNull($payment->preference_expired_at);
    }

    public function test_approval_expires_the_preference_and_the_command_retries_when_it_fails(): void
    {
        $raffle = $this->raffle();
        $payment = $this->checkoutPro($raffle);
        Http::fake([
            'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [$this->attempt($payment, 701)]]),
            'api.mercadopago.com/checkout/preferences/pref-1' => Http::sequence()
                ->push(['message' => 'internal'], 500)
                ->push(['id' => 'pref-1']),
        ]);

        $synced = app(NumberPaymentSync::class)->sync($payment)->fresh();

        $this->assertSame(NumberPayment::STATUS_APPROVED, $synced->status);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation($raffle, 3));
        $this->assertNull($synced->preference_expired_at);

        $this->artisan('payments:sync-pending')->assertSuccessful();

        $this->assertNotNull($payment->fresh()->preference_expired_at);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/checkout/preferences/pref-1')
            && $request['expires'] === true);
    }

    public function test_command_respects_the_limit_in_every_query_and_rotates_the_payments(): void
    {
        $raffle = $this->raffle();
        $pix = fn (array $attributes) => NumberPayment::factory()->pending()->create($attributes + [
            'raffle_id' => $raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
        ]);
        $valid = collect(range(1, 3))->map(fn () => $pix(['expires_at' => now()->addMinutes(20)]));
        $superseded = collect(range(1, 3))->map(fn () => $pix([
            'status' => NumberPayment::STATUS_SUPERSEDED,
            'gateway_status' => null,
            'expires_at' => now()->addMinutes(10),
        ]));
        $overdue = collect(range(1, 3))->map(fn () => $pix(['expires_at' => now()->subHours(3)]));
        Http::fake(['api.mercadopago.com/*' => Http::response(['message' => 'internal'], 500)]);

        $this->artisan('payments:sync-pending', ['--limit' => 2])->assertSuccessful();

        Http::assertSentCount(6);
        foreach ([$valid, $superseded, $overdue] as $group) {
            $this->assertSame(2, $group->filter(fn (NumberPayment $payment) => $payment->fresh()->checked_at !== null)->count());
            $this->assertNull($group->last()->fresh()->checked_at);
        }

        $this->travel(1)->minutes();
        $this->artisan('payments:sync-pending', ['--limit' => 2])->assertSuccessful();

        Http::assertSentCount(12);
        foreach ([$valid, $superseded, $overdue] as $group) {
            $this->assertNotNull($group->last()->fresh()->checked_at);
        }
        // Erro de API não muda nada
        $this->assertSame(NumberPayment::STATUS_PENDING, $overdue->first()->fresh()->status);
        $this->assertSame(NumberPayment::STATUS_SUPERSEDED, $superseded->first()->fresh()->status);
    }

    public function test_webhook_with_the_buyer_lock_taken_answers_503_without_changing_anything(): void
    {
        $raffle = $this->raffle();
        $payment = NumberPayment::factory()->pending()->create([
            'raffle_id' => $raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'gateway_payment_id' => '555',
        ]);
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->attempt($payment, 555))]);
        $this->holdBuyerLock($raffle);

        $this->notify('555')->assertStatus(503);

        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame(Raffle::RESERVED, $this->situation($raffle, 3));

        $this->releaseBuyerLock($raffle);
        $this->notify('555')->assertOk();

        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation($raffle, 3));
    }

    public function test_command_skips_a_payment_whose_buyer_lock_is_taken_and_applies_it_on_the_next_run(): void
    {
        $raffle = $this->raffle();
        $payment = NumberPayment::factory()->pending()->create([
            'raffle_id' => $raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'gateway_payment_id' => '555',
        ]);
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->attempt($payment, 555))]);
        $this->holdBuyerLock($raffle);

        $this->artisan('payments:sync-pending')->assertSuccessful();
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);

        $this->releaseBuyerLock($raffle);
        $this->artisan('payments:sync-pending')->assertSuccessful();

        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation($raffle, 3));
    }
}
