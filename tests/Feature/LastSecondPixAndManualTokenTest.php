<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\AdminRafflePayments;
use App\Services\NumberPaymentSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pix pago no último segundo (a reserva só é liberada depois da tolerância e do cancelamento confirmado no Mercado Pago),
 * conta do token manual gravada na conta mercadopago, busca por referência paginada e estorno da tentativa principal com outra
 * aprovada no mesmo link.
 */
class LastSecondPixAndManualTokenTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    private Customer $buyer;

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['rifa.pix_release_grace_minutes' => 10]);

        $this->owner = Customer::factory()->withMercadoPago()->create();
        $this->buyer = Customer::factory()->create();
        $this->raffle = Raffle::factory()
            ->withNumbers([3, 7], Raffle::RESERVED, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'share_code' => 'moto']);
    }

    private function pix(array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->pending()->create($attributes + [
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => '555',
            'gateway_status' => 'pending',
            'expires_at' => now()->subMinutes(15),
        ]);
    }

    /** @return array<string, mixed> */
    private function mpPayment(NumberPayment $payment, string $status, array $overrides = []): array
    {
        return $overrides + [
            'id' => 555,
            'status' => $status,
            'status_detail' => $status === 'approved' ? 'accredited' : ($status === 'cancelled' ? 'by_collector' : 'pending_waiting_transfer'),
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

    /**
     * @param  array{access_token?: string}  $credentials
     * @param  array{external_account_id?: string}  $attributes
     */
    private function manualOwner(string $token = 'APP_USR-MANUAL', array $attributes = [], array $credentials = []): Customer
    {
        return Customer::factory()->withMercadoPago(['manual_access_token' => $token] + $credentials, $attributes)->create();
    }

    private function assertNoCancelSent(): void
    {
        Http::assertNotSent(fn (HttpRequest $request) => $request->method() === 'PUT');
    }

    public function test_expired_pix_still_pending_is_cancelled_at_mercado_pago_and_only_then_released(): void
    {
        $payment = $this->pix();
        Http::fake(['api.mercadopago.com/v1/payments/555' => fn (HttpRequest $request) => $request->method() === 'PUT'
            ? Http::response($this->mpPayment($payment, 'cancelled'))
            : Http::response($this->mpPayment($payment, 'pending'))]);

        $synced = $this->sync($payment);

        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PUT' && $request['status'] === 'cancelled');
        $this->assertSame(NumberPayment::STATUS_EXPIRED, $synced->status);
        $this->assertSame('cancelled', $synced->gateway_status);
        $this->assertNotNull($synced->released_at);
        $this->assertNull($this->situation(3));
        $this->assertNull($this->situation(7));
    }

    public function test_expired_pix_within_the_release_grace_is_neither_cancelled_nor_released(): void
    {
        $payment = $this->pix(['expires_at' => now()->subMinutes(5)]);
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->mpPayment($payment, 'pending'))]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_EXPIRED, $synced->status);
        $this->assertNull($synced->released_at);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
        $this->assertNoCancelSent();
    }

    public function test_failed_cancellation_keeps_the_reservation(): void
    {
        $payment = $this->pix();
        Http::fake(['api.mercadopago.com/v1/payments/555' => fn (HttpRequest $request) => $request->method() === 'PUT'
            ? Http::response(['message' => 'down'], 500)
            : Http::response($this->mpPayment($payment, 'pending'))]);

        $synced = $this->sync($payment);

        $this->assertSame('pending', $synced->gateway_status);
        $this->assertNull($synced->released_at);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
        $this->assertSame(Raffle::RESERVED, $this->situation(7));
    }

    public function test_pix_paid_at_the_last_second_gets_the_normal_approval_instead_of_the_release(): void
    {
        $payment = $this->pix();
        $gets = 0;
        Http::fake(['api.mercadopago.com/v1/payments/555' => function (HttpRequest $request) use ($payment, &$gets) {
            if ($request->method() === 'PUT') {
                return Http::response(['message' => 'payment already approved'], 400);
            }

            return Http::response($this->mpPayment($payment, ++$gets === 1 ? 'pending' : 'approved'));
        }]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_APPROVED, $synced->status);
        $this->assertNull($synced->released_at);
        $this->assertFalse($synced->hasIssue());
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(7));
    }

    public function test_cancel_answered_with_approved_gives_the_approval(): void
    {
        $payment = $this->pix(['status' => NumberPayment::STATUS_EXPIRED]);
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->mpPayment($payment, 'approved'))]);

        $released = app(NumberPaymentSync::class)->releaseIfUnpaid($payment->load('raffle'));

        $this->assertSame([], $released);
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
    }

    public function test_sync_command_cancels_and_releases_a_pix_past_the_grace(): void
    {
        $payment = $this->pix(['status' => NumberPayment::STATUS_EXPIRED, 'checked_at' => now()->subMinutes(5)]);
        Http::fake(['api.mercadopago.com/v1/payments/555' => fn (HttpRequest $request) => $request->method() === 'PUT'
            ? Http::response($this->mpPayment($payment, 'cancelled'))
            : Http::response($this->mpPayment($payment, 'pending'))]);

        $this->artisan('payments:sync-pending')->assertSuccessful();

        $this->assertNotNull($payment->fresh()->released_at);
        $this->assertNull($this->situation(3));
    }

    public function test_manual_token_stores_the_account_and_same_account_pending_is_not_other_account(): void
    {
        $owner = $this->manualOwner('');
        $raffle = Raffle::factory()->create(['customer_id' => $owner->id]);
        $pending = NumberPayment::factory()->pending()->create(['raffle_id' => $raffle->id, 'gateway_collector_id' => '456']);
        Http::fake(['api.mercadopago.com/users/me' => Http::response(['id' => 456, 'nickname' => 'DONO'])]);

        $this->actingAs($owner, 'admin')
            ->post('/admin/customer/setPayments', ['access_token' => 'APP_USR-MANUAL'])
            ->assertRedirect('/admin/customer/payment?status=payments_updated');

        $owner->refresh();
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/users/me')
            && $request->hasHeader('Authorization', 'Bearer APP_USR-MANUAL'));
        $this->assertSame('456', $owner->mercadoPagoAccountId());
        $this->assertSame('APP_USR-MANUAL', $owner->mercadoPagoToken());
        $this->assertFalse($pending->fresh()->isFromOtherAccount(app(AdminRafflePayments::class)->ownerAccounts($raffle->fresh())));
        $this->assertTrue($pending->fresh()->isFromOtherAccount(['mercadopago' => '999']));
    }

    public function test_invalid_manual_token_is_refused_with_a_message(): void
    {
        $owner = $this->manualOwner('APP_USR-OLD', ['external_account_id' => '456']);
        Http::fake(['api.mercadopago.com/users/me' => Http::response(['message' => 'invalid access token'], 401)]);

        $this->actingAs($owner, 'admin')
            ->post('/admin/customer/setPayments', ['access_token' => 'APP_USR-WRONG', 'type_key' => 'email', 'pix_key' => 'dono@example.com'])
            ->assertRedirect('/admin/customer/payment?status=mp_token_invalid');

        $owner->refresh();
        $this->assertSame('APP_USR-OLD', $owner->mercadoPagoToken());
        $this->assertSame('456', $owner->mercadoPagoAccountId());
        $this->assertSame('dono@example.com', $owner->settingsArray()['payments']['pix']['pix_key']);

        $this->actingAs($owner, 'admin')
            ->get('/admin/customer/payment?status=mp_token_invalid')
            ->assertOk()
            ->assertSee(__('admin.settings.flash.mp_token_invalid', [], 'pt_BR'));
        $this->assertNotSame(__('admin.settings.flash.mp_token_invalid', [], 'pt_BR'), __('admin.settings.flash.mp_token_invalid', [], 'en'));
    }

    public function test_disconnecting_oauth_keeps_the_account_of_the_manual_token(): void
    {
        $owner = $this->manualOwner('APP_USR-MANUAL', ['external_account_id' => '456'], ['access_token' => 'OAUTH']);
        Http::fake(['api.mercadopago.com/users/me' => Http::response(['id' => 456])]);

        $this->actingAs($owner, 'admin')
            ->post('/admin/customer/mercadopago/disconnect')
            ->assertRedirect('/admin/customer/payment?status=mp_disconnected');

        $owner->refresh();
        $this->assertFalse($owner->hasMercadoPagoConnected());
        $this->assertSame('456', $owner->mercadoPagoAccountId());
    }

    public function test_refresh_command_fills_the_missing_account_of_manual_tokens(): void
    {
        $manual = $this->manualOwner();
        $failing = $this->manualOwner('APP_USR-BROKEN');
        Http::fake(['api.mercadopago.com/users/me' => fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer APP_USR-MANUAL')
            ? Http::response(['id' => 789])
            : Http::response(['message' => 'down'], 500)]);

        $this->artisan('mercadopago:refresh-tokens')->assertSuccessful();

        $this->assertSame('789', $manual->fresh()->mercadoPagoAccountId());
        $this->assertNull($failing->fresh()->mercadoPagoAccountId());
    }

    public function test_reference_search_reads_the_next_pages_and_finds_the_approved_attempt(): void
    {
        $payment = NumberPayment::factory()->pending()->create([
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => null,
            'gateway_reference_id' => null,
            'gateway_status' => null,
            'qr_code' => null,
            'checkout_url' => 'https://mp.test/checkout',
            'expires_at' => now()->addHours(2),
        ]);
        $rejected = array_map(fn (int $id) => $this->mpPayment($payment, 'rejected', ['id' => $id, 'status_detail' => 'cc_rejected_other_reason']), range(1, 50));
        Http::fake(['api.mercadopago.com/v1/payments/search*' => fn (HttpRequest $request) => (int) ($request->data()['offset'] ?? 0) === 0
            ? Http::response(['paging' => ['total' => 51, 'limit' => 50, 'offset' => 0], 'results' => $rejected])
            : Http::response(['paging' => ['total' => 51, 'limit' => 50, 'offset' => 50], 'results' => [$this->mpPayment($payment, 'approved', ['id' => 999])]])]);

        $synced = $this->sync($payment);

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'offset=50'));
        $this->assertSame(NumberPayment::STATUS_APPROVED, $synced->status);
        $this->assertSame('999', $synced->gateway_payment_id);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
    }

    public function test_reference_search_page_failure_changes_nothing(): void
    {
        $payment = NumberPayment::factory()->pending()->create([
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => null,
            'gateway_reference_id' => null,
            'gateway_status' => null,
            'qr_code' => null,
            'checkout_url' => 'https://mp.test/checkout',
            'expires_at' => now()->subHours(2),
        ]);
        $rejected = array_map(fn (int $id) => $this->mpPayment($payment, 'rejected', ['id' => $id]), range(1, 50));
        Http::fake(['api.mercadopago.com/v1/payments/search*' => fn (HttpRequest $request) => (int) ($request->data()['offset'] ?? 0) === 0
            ? Http::response(['paging' => ['total' => 80], 'results' => $rejected])
            : Http::response(['message' => 'down'], 500)]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_PENDING, $synced->status);
        $this->assertNull($synced->released_at);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
    }

    public function test_refund_of_the_main_attempt_with_another_approved_on_the_same_link_keeps_the_numbers(): void
    {
        $raffle = Raffle::factory()
            ->withNumbers([3, 7], Raffle::UNAVAILABLE, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'share_code' => 'carro']);
        $payment = NumberPayment::factory()->create([
            'raffle_id' => $raffle->id,
            'customer_id' => $this->buyer->id,
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'status' => NumberPayment::STATUS_APPROVED,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => '701',
            'gateway_reference_id' => 'pref-1',
            'gateway_status' => 'approved',
            'gateway_duplicate_payment_ids' => ['702'],
            'issue' => NumberPayment::ISSUE_DUPLICATE,
            'issue_numbers' => [3, 7],
            'qr_code' => null,
            'checkout_url' => 'https://mp.test/checkout',
            'paid_at' => now()->subHour(),
            'preference_expired_at' => now()->subHour(),
            'expires_at' => now()->addHour(),
        ]);
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => [
            $this->mpPayment($payment, 'approved', ['id' => 702]),
            $this->mpPayment($payment, 'refunded', ['id' => 701, 'status_detail' => 'refunded']),
        ]])]);

        $synced = $this->sync($payment);

        $this->assertSame(NumberPayment::STATUS_APPROVED, $synced->status);
        $this->assertSame('702', $synced->gateway_payment_id);
        $this->assertNull($synced->gateway_duplicate_payment_ids);
        $this->assertNull($synced->refunded_at);
        $this->assertSame(NumberPayment::ISSUE_REFUND_REPLACED, $synced->issue);
        $this->assertTrue($synced->hasOpenIssue());
        $this->assertSame(Raffle::UNAVAILABLE, $raffle->takenNumbers()->where('number', 3)->value('situation'));
        $this->assertSame(Raffle::UNAVAILABLE, $raffle->takenNumbers()->where('number', 7)->value('situation'));

        $text = app(AdminRafflePayments::class)->issueText($raffle, $synced->load('customer'));
        $this->assertStringContainsString('702', $text);
        $this->assertStringContainsString('segue valendo', $text);
        app()->setLocale('en');
        $this->assertStringContainsString('still counts', app(AdminRafflePayments::class)->issueText($raffle, $synced));

        // Reconsulta: nada muda (idempotente)
        $again = $this->sync($synced);
        $this->assertSame('702', $again->gateway_payment_id);
        $this->assertSame(NumberPayment::STATUS_APPROVED, $again->status);
        $this->assertSame(NumberPayment::ISSUE_REFUND_REPLACED, $again->issue);
        $this->assertSame(2, $raffle->takenNumbers()->where('customer_id', $this->buyer->id)->where('situation', Raffle::UNAVAILABLE)->count());
    }
}
