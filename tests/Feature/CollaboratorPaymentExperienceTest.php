<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * O que o colaborador vê do pagamento: status do Pix (ocorrência, vencimento, números confirmados),
 * retorno do Checkout Pro e pagamento pendente no "Meus números".
 */
class CollaboratorPaymentExperienceTest extends TestCase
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

        $this->owner = Customer::factory()->create(['mp_access_token' => 'OWNER-TOKEN', 'mp_user_id' => '123']);
        $this->buyer = Customer::factory()->create();
        $this->raffle = Raffle::factory()
            ->withNumbers([3, 7], Raffle::RESERVED, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'share_code' => 'moto', 'total_numbers' => 100]);
    }

    /** Pagamento do comprador nesta rifa, já conferido agora (o polling não consulta a API). */
    private function payment(array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->create($attributes + [
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'amount' => 20,
            'checked_at' => now(),
        ]);
    }

    private function markPaid(array $numbers, int $customerId): void
    {
        foreach ($numbers as $number) {
            $this->raffle->takenNumbers()->where('number', $number)->update(['situation' => Raffle::UNAVAILABLE, 'customer_id' => $customerId]);
        }
    }

    public function test_pending_pix_status_includes_expiry_and_no_issue(): void
    {
        $payment = $this->payment(['expires_at' => now()->addMinutes(20)]);

        $this->actingAs($this->buyer, 'website')
            ->getJson('/checkout/moto/pix/'.$payment->id)
            ->assertOk()
            ->assertJson([
                'status' => NumberPayment::STATUS_PENDING,
                'expires_at' => $payment->expires_at->toIso8601String(),
                'issue' => null,
                'issue_numbers' => [],
                'issue_message' => null,
                'confirmed' => [],
                'reserved' => [3, 7],
            ]);
    }

    public function test_approved_pix_with_lost_number_tells_the_buyer_the_owner_will_resolve_it(): void
    {
        $this->markPaid([3], $this->buyer->id);
        $this->markPaid([7], Customer::factory()->create()->id);
        $payment = $this->payment(['status' => NumberPayment::STATUS_APPROVED, 'paid_at' => now(), 'issue' => NumberPayment::ISSUE_NUMBERS_TAKEN, 'issue_numbers' => [7]]);

        $response = $this->actingAs($this->buyer, 'website')->getJson('/checkout/moto/pix/'.$payment->id)->assertOk();

        $response->assertJson([
            'status' => NumberPayment::STATUS_APPROVED,
            'issue' => NumberPayment::ISSUE_NUMBERS_TAKEN,
            'issue_numbers' => [7],
            'confirmed' => [3],
            'paid' => [3],
            'reserved' => [],
        ]);
        $this->assertSame(__('raffle.payment_issue.numbers_taken', ['numbers' => '007']), $response->json('issue_message'));
    }

    public function test_superseded_and_refunded_pix_are_reported_with_current_numbers(): void
    {
        $superseded = $this->payment(['status' => NumberPayment::STATUS_SUPERSEDED]);
        $refunded = $this->payment(['status' => NumberPayment::STATUS_REFUNDED, 'issue' => NumberPayment::ISSUE_REFUNDED_AFTER_APPROVAL, 'numbers' => [9]]);

        $this->actingAs($this->buyer, 'website')
            ->getJson('/checkout/moto/pix/'.$superseded->id)
            ->assertOk()
            ->assertJson(['status' => NumberPayment::STATUS_SUPERSEDED, 'issue_message' => null, 'confirmed' => [], 'reserved' => [3, 7]]);

        $response = $this->actingAs($this->buyer, 'website')->getJson('/checkout/moto/pix/'.$refunded->id)->assertOk();
        $response->assertJson(['status' => NumberPayment::STATUS_REFUNDED, 'confirmed' => []]);
        $this->assertSame(__('raffle.payment_issue.refunded_after_approval'), $response->json('issue_message'));
        Http::assertNothingSent();
    }

    public function test_checkout_pro_return_shows_review_state_for_in_process_payments(): void
    {
        $this->payment(['method' => NumberPayment::METHOD_CHECKOUT_PRO, 'mp_status' => 'in_process', 'qr_code' => null]);

        $this->actingAs($this->buyer, 'website')
            ->get('/checkoutFinish/moto?type_payment=mp')
            ->assertOk()
            ->assertSee(__('raffle.finish_review_title'))
            ->assertDontSee(__('raffle.paid_numbers'));
    }

    public function test_checkout_pro_return_shows_confirmed_numbers_only_to_the_buyer(): void
    {
        $this->markPaid([3, 7], $this->buyer->id);
        $this->payment(['method' => NumberPayment::METHOD_CHECKOUT_PRO, 'status' => NumberPayment::STATUS_APPROVED, 'paid_at' => now(), 'qr_code' => null]);

        $this->actingAs($this->buyer, 'website')
            ->get('/checkoutFinish/moto?type_payment=mp')
            ->assertOk()
            ->assertSee(__('raffle.finish_approved_title'))
            ->assertSee(['--i:0">003</li>', '--i:1">007</li>', 'data-celebrate'], false)
            ->assertDontSee('http-equiv="refresh"', false);

        $this->actingAs(Customer::factory()->create(), 'website')
            ->get('/checkoutFinish/moto?type_payment=mp')
            ->assertOk()
            ->assertSee(__('raffle.finish_thanks_title'))
            ->assertDontSee('rf-finish__number');
    }

    public function test_already_paid_button_shows_the_pending_pix_and_refreshes_until_confirmed(): void
    {
        $this->payment(['method' => NumberPayment::METHOD_PIX, 'expires_at' => now()->addMinutes(20)]);

        $this->actingAs($this->buyer, 'website')
            ->get('/checkoutFinish/moto')
            ->assertOk()
            ->assertSee(__('raffle.finish_waiting_title'))
            ->assertSee($this->raffle->title)
            ->assertSee('content="8;url='.url('/checkoutFinish/moto?refreshed=1').'"', false)
            ->assertDontSee('rf-finish--still')
            ->assertDontSee('dono da rifa para confirmar');

        // O recarregamento automático não repete a animação de entrada
        $this->actingAs($this->buyer, 'website')
            ->get('/checkoutFinish/moto?refreshed=1')
            ->assertOk()
            ->assertSee('rf-finish--still');
    }

    public function test_already_paid_button_shows_the_confirmed_pix_numbers(): void
    {
        $this->markPaid([3, 7], $this->buyer->id);
        $this->payment(['method' => NumberPayment::METHOD_PIX, 'status' => NumberPayment::STATUS_APPROVED, 'paid_at' => now()]);

        $this->actingAs($this->buyer, 'website')
            ->get('/checkoutFinish/moto')
            ->assertOk()
            ->assertSee(__('raffle.finish_approved_title'))
            ->assertSee('--i:0">003</li>', false)
            ->assertSee('data-celebrate', false);
    }

    public function test_expired_pix_offers_to_try_again(): void
    {
        $this->payment(['method' => NumberPayment::METHOD_PIX, 'status' => NumberPayment::STATUS_EXPIRED]);

        $this->actingAs($this->buyer, 'website')
            ->get('/checkoutFinish/moto')
            ->assertOk()
            ->assertSee(__('raffle.finish_expired_title'))
            ->assertSee(__('raffle.finish_retry'))
            ->assertDontSee('http-equiv="refresh"', false);
    }

    public function test_checkout_pro_return_with_issue_and_failure(): void
    {
        $this->markPaid([3], $this->buyer->id);
        $this->payment([
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'status' => NumberPayment::STATUS_APPROVED,
            'paid_at' => now(),
            'issue' => NumberPayment::ISSUE_RAFFLE_CLOSED,
            'issue_numbers' => [3, 7],
        ]);

        $this->actingAs($this->buyer, 'website')
            ->get('/checkoutFinish/moto?type_payment=mp')
            ->assertOk()
            ->assertSee(__('raffle.finish_received_title'))
            ->assertSee(__('raffle.payment_issue.raffle_closed'));

        $this->get('/checkoutFinish/moto?status_sys=mp_failure')->assertRedirect('/share/moto?status=payment_failed');
    }

    public function test_finish_page_escapes_the_share_code(): void
    {
        $this->get('/checkoutFinish/%3Cimg%20onerror%3Dx%3E')->assertOk()->assertDontSee('<img onerror=x>', false);
    }

    public function test_my_numbers_shows_the_pending_pix_without_the_qr_code(): void
    {
        $payment = $this->payment(['qr_code' => 'SECRET-PIX-CODE']);

        $response = $this->actingAs($this->buyer, 'website')->getJson('/share/moto/mine')->assertOk();

        $response->assertJson(['pending_payment' => [
            'id' => $payment->id,
            'method' => NumberPayment::METHOD_PIX,
            'numbers' => [3, 7],
            'in_review' => false,
            'expires_at' => $payment->expires_at->toIso8601String(),
        ]]);
        $this->assertStringNotContainsString('SECRET-PIX-CODE', $response->getContent());
        Http::assertNothingSent();
    }

    public function test_my_numbers_flags_checkout_pro_in_review_and_hides_expired_pix(): void
    {
        $expired = $this->payment(['expires_at' => now()->subMinute()]);

        $this->actingAs($this->buyer, 'website')->getJson('/share/moto/mine')->assertOk()->assertJson(['pending_payment' => null]);

        $expired->update(['status' => NumberPayment::STATUS_EXPIRED]);
        $this->payment(['method' => NumberPayment::METHOD_CHECKOUT_PRO, 'mp_status' => 'in_process', 'qr_code' => null]);

        $this->actingAs($this->buyer, 'website')
            ->getJson('/share/moto/mine')
            ->assertOk()
            ->assertJson(['pending_payment' => ['method' => NumberPayment::METHOD_CHECKOUT_PRO, 'in_review' => true]]);
    }

    public function test_my_numbers_syncs_a_stale_pending_pix_with_the_api(): void
    {
        $payment = $this->payment(['checked_at' => null, 'mp_payment_id' => '555']);
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response([
            'id' => 555, 'status' => 'approved', 'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => 20, 'currency_id' => 'BRL', 'collector_id' => 123,
        ])]);

        $this->actingAs($this->buyer, 'website')
            ->getJson('/share/moto/mine')
            ->assertOk()
            ->assertJson(['pending_payment' => null, 'paid' => [3, 7], 'reserved' => []]);
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
    }
}
