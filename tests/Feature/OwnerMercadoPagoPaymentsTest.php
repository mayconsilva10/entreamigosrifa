<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pagamento dos números direto na conta Mercado Pago do dono, com baixa automática
 * (Pix na página, webhook do dono, polling, Checkout Pro e comando agendado).
 */
class OwnerMercadoPagoPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    private Customer $buyer;

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutVite();

        $this->owner = Customer::factory()->withMercadoPago()->create();
        $this->buyer = Customer::factory()->create(['name' => 'Maria Souza']);
        $this->raffle = Raffle::factory()
            ->withNumbers([3, 7], Raffle::RESERVED, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'share_code' => 'moto']);
    }

    private function pendingPayment(array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->create($attributes + [
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => '555',
        ]);
    }

    /** @return array<string, mixed> */
    private function approvedPayment(NumberPayment $payment, float $amount = 20): array
    {
        return ['id' => 555, 'status' => 'approved', 'external_reference' => 'np:'.$payment->id, 'transaction_amount' => $amount, 'currency_id' => 'BRL', 'collector_id' => 123];
    }

    private function situation(int $number): ?string
    {
        return $this->raffle->takenNumbers()->where('number', $number)->value('situation');
    }

    public function test_pix_is_created_on_owner_account_and_reused_for_the_same_numbers(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments' => Http::response([
            'id' => 555,
            'status' => 'pending',
            'date_of_expiration' => now()->addMinutes(31)->toIso8601String(),
            'point_of_interaction' => ['transaction_data' => ['qr_code' => 'PIX-DO-DONO', 'qr_code_base64' => 'QUJD']],
        ])]);

        $response = $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix');

        $payment = NumberPayment::query()->sole();
        $response->assertOk()->assertJson([
            'id' => $payment->id,
            'qr_code' => 'PIX-DO-DONO',
            'qr_code_base64' => 'QUJD',
            'numbers' => [3, 7],
            'total_pay_label' => 'R$ 20,00',
            'status_url' => url('/checkout/moto/pix/'.$payment->id),
        ]);
        $this->assertSame('555', $payment->gateway_payment_id);
        $this->assertSame(20.0, $payment->amount);

        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer OWNER-TOKEN')
            && $request['external_reference'] === 'np:'.$payment->id
            && $request['transaction_amount'] == 20
            && $request['payment_method_id'] === 'pix');

        $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix')->assertOk()->assertJson(['id' => $payment->id]);
        Http::assertSentCount(1);
    }

    public function test_payments_send_buyer_and_item_details_for_the_anti_fraud_review(): void
    {
        $this->buyer->update(['email' => 'maria@example.com', 'phone' => '18991234567']);
        Http::fake([
            'api.mercadopago.com/v1/payments' => Http::response([
                'id' => 555,
                'status' => 'pending',
                'point_of_interaction' => ['transaction_data' => ['qr_code' => 'PIX', 'qr_code_base64' => 'QUJD']],
            ]),
            'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'PREF-1', 'init_point' => 'https://mp.test/pay']),
        ]);

        $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix')->assertOk();

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/v1/payments')
            && $request['payer']['email'] === 'maria@example.com'
            && $request['payer']['last_name'] === 'Souza'
            && $request['additional_info']['items'][0]['id'] === 'rifa-'.$this->raffle->id
            && $request['additional_info']['items'][0]['quantity'] === 2
            && $request['additional_info']['payer']['phone'] === ['area_code' => '18', 'number' => '991234567']);

        NumberPayment::query()->delete();
        $this->actingAs($this->buyer, 'website')->get('/getMercadoPagoCheckOut/moto')->assertRedirect('https://mp.test/pay');

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/checkout/preferences')
            && ! isset($request['binary_mode'])
            && $request['payer'] === ['name' => 'Maria', 'surname' => 'Souza', 'email' => 'maria@example.com', 'phone' => ['area_code' => '18', 'number' => '991234567']]
            && str_starts_with($request['items'][0]['description'], 'Rifa '));
    }

    public function test_pix_failure_returns_error_without_leaving_a_payment(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments' => Http::response(['message' => 'bad'], 400)]);

        $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix')->assertStatus(502);

        $this->assertDatabaseCount('number_payments', 0);
    }

    public function test_pix_requires_reserved_numbers_and_owner_mercado_pago(): void
    {
        $this->postJson('/checkout/moto/pix')->assertUnauthorized();

        $other = Customer::factory()->create();
        $this->actingAs($other, 'website')->postJson('/checkout/moto/pix')->assertStatus(422);

        Raffle::factory()->withNumbers([1], Raffle::RESERVED, $other->id)->create(['share_code' => 'manual']);
        $this->actingAs($other, 'website')->postJson('/checkout/manual/pix')->assertNotFound();
    }

    public function test_webhook_confirms_only_the_paid_numbers_and_is_idempotent(): void
    {
        $this->raffle->takenNumbers()->create(['number' => 9, 'situation' => Raffle::RESERVED, 'customer_id' => $this->buyer->id]);
        $payment = $this->pendingPayment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->approvedPayment($payment))]);

        $this->postJson('/webhooks/mercadopago/owner/'.$this->owner->id, ['type' => 'payment', 'data' => ['id' => '555']])->assertOk();
        $this->postJson('/webhooks/mercadopago/owner/'.$this->owner->id, ['type' => 'payment', 'data' => ['id' => '555']])->assertOk();

        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->paid_at);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(7));
        $this->assertSame(Raffle::RESERVED, $this->situation(9));
        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer OWNER-TOKEN'));
    }

    public function test_webhook_retakes_numbers_whose_reservation_was_cancelled(): void
    {
        $payment = $this->pendingPayment();
        $this->raffle->takenNumbers()->where('number', 7)->delete();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->approvedPayment($payment))]);

        $this->postJson('/webhooks/mercadopago/owner/'.$this->owner->id, ['type' => 'payment', 'data' => ['id' => '555']])->assertOk();

        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(7));
        $this->assertSame($this->buyer->id, $this->raffle->takenNumbers()->where('number', 7)->value('customer_id'));
    }

    public function test_webhook_ignores_payments_of_another_owner_and_underpaid_amounts(): void
    {
        $intruder = Customer::factory()->withMercadoPago(['access_token' => 'INTRUDER'], [])->create();
        $payment = $this->pendingPayment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::sequence()
            ->push($this->approvedPayment($payment))
            ->push($this->approvedPayment($payment, 1.0))]);

        $this->postJson('/webhooks/mercadopago/owner/'.$intruder->id, ['type' => 'payment', 'data' => ['id' => '555']])->assertOk();
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);

        $this->postJson('/webhooks/mercadopago/owner/'.$this->owner->id, ['type' => 'payment', 'data' => ['id' => '555']])->assertOk();
        $this->assertSame(NumberPayment::STATUS_REJECTED, $payment->fresh()->status);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));
    }

    public function test_webhook_signature_is_checked_for_oauth_owners(): void
    {
        config(['services.mercadopago.webhook_secret' => 'segredo']);
        $payment = $this->pendingPayment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->approvedPayment($payment))]);
        $url = '/webhooks/mercadopago/owner/'.$this->owner->id.'?data.id=555&type=payment';
        $ts = (string) now()->getTimestamp();

        $this->withHeaders(['x-signature' => 'ts='.$ts.',v1=invalida', 'x-request-id' => 'req-1'])
            ->postJson($url, ['type' => 'payment', 'data' => ['id' => '555']])
            ->assertUnauthorized();
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);

        $signature = hash_hmac('sha256', 'id:555;request-id:req-1;ts:'.$ts.';', 'segredo');
        $this->withHeaders(['x-signature' => 'ts='.$ts.',v1='.$signature, 'x-request-id' => 'req-1'])
            ->postJson($url, ['type' => 'payment', 'data' => ['id' => '555']])
            ->assertOk();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
    }

    public function test_status_polling_syncs_with_the_api_and_is_private_to_the_buyer(): void
    {
        $payment = $this->pendingPayment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response($this->approvedPayment($payment))]);

        $this->actingAs(Customer::factory()->create(), 'website')
            ->getJson('/checkout/moto/pix/'.$payment->id)
            ->assertNotFound();

        $this->actingAs($this->buyer, 'website')
            ->getJson('/checkout/moto/pix/'.$payment->id)
            ->assertOk()
            ->assertJson(['status' => 'approved', 'paid' => [3, 7], 'reserved' => []]);
    }

    public function test_status_polling_does_not_hit_the_api_on_every_request(): void
    {
        $payment = $this->pendingPayment(['checked_at' => now()]);
        Http::fake();

        $this->actingAs($this->buyer, 'website')
            ->getJson('/checkout/moto/pix/'.$payment->id)
            ->assertOk()
            ->assertJson(['status' => 'pending']);

        Http::assertNothingSent();
    }

    public function test_checkout_pro_redirects_to_owner_preference(): void
    {
        Http::fake(['api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'PREF-1', 'init_point' => 'https://mp.test/pay'])]);

        $this->actingAs($this->buyer, 'website')->get('/getMercadoPagoCheckOut/moto')->assertRedirect('https://mp.test/pay');

        $payment = NumberPayment::query()->sole();
        $this->assertSame(NumberPayment::METHOD_CHECKOUT_PRO, $payment->method);
        $this->assertSame([3, 7], $payment->numbers);
        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer OWNER-TOKEN')
            && $request['external_reference'] === 'np:'.$payment->id
            && $request['items'][0]['quantity'] === 2);
    }

    public function test_checkout_return_trusts_the_api_not_the_query_string(): void
    {
        $payment = $this->pendingPayment(['method' => NumberPayment::METHOD_CHECKOUT_PRO, 'gateway_payment_id' => null]);
        Http::fake([
            'api.mercadopago.com/v1/payments/999' => Http::response(['id' => 999, 'status' => 'approved', 'external_reference' => 'np:12345', 'transaction_amount' => 20]),
            'api.mercadopago.com/v1/payments/556' => Http::response(['id' => 556, 'status' => 'approved', 'external_reference' => 'np:'.$payment->id, 'transaction_amount' => 20, 'currency_id' => 'BRL', 'collector_id' => 123]),
        ]);

        $this->get('/checkoutFinish/moto?number_payment='.$payment->id.'&status_sys=mp_success&payment_id=999')
            ->assertRedirect('/checkoutFinish/moto?type_payment=mp');
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertNull($payment->fresh()->gateway_payment_id);

        $this->get('/checkoutFinish/moto?number_payment='.$payment->id.'&status_sys=mp_success&payment_id=556');
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
        $this->assertSame('556', $payment->fresh()->gateway_payment_id);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
    }

    public function test_sync_command_approves_lost_webhooks_and_expires_old_pix(): void
    {
        $payment = $this->pendingPayment();
        $old = $this->pendingPayment(['gateway_payment_id' => '777', 'customer_id' => Customer::factory()->create()->id, 'numbers' => [50], 'expires_at' => now()->subHours(3)]);
        Http::fake([
            'api.mercadopago.com/v1/payments/555' => Http::response($this->approvedPayment($payment)),
            'api.mercadopago.com/v1/payments/777' => Http::response(['id' => 777, 'status' => 'pending', 'external_reference' => 'np:'.$old->id, 'collector_id' => 123]),
        ]);

        $this->artisan('payments:sync-pending')->assertSuccessful();

        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
        $this->assertSame(NumberPayment::STATUS_EXPIRED, $old->fresh()->status);
        // Duas consultas e um cancelamento do Pix vencido que o Mercado Pago ainda dá como aberto (antes de liberar)
        Http::assertSentCount(3);
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/v1/payments/777'));
    }

    public function test_raffle_page_offers_automatic_pix_when_owner_has_mercado_pago(): void
    {
        $html = $this->actingAs($this->buyer, 'website')->get('/share/moto')->assertOk()->getContent();

        $this->assertSame(1, preg_match('/window\.__RAFFLE__ = (\{.*\});/', $html, $match));
        $data = json_decode($match[1], true);

        $this->assertSame(url('/checkout/moto/pix'), $data['endpoints']['pix'] ?? null);
        $this->assertSame(url('/getMercadoPagoCheckOut/moto'), $data['endpoints']['mercadoPago'] ?? null);
    }
}
