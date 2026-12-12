<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\NumberPaymentSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "Marcar como resolvida": só o dono da rifa, os contadores ignoram a resolvida, ela continua no histórico
 * e uma ocorrência nova no mesmo pagamento reabre. Também mostra a liberação automática da reserva.
 */
class PaymentIssueResolutionTest extends TestCase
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
        $this->buyer = Customer::factory()->create(['name' => 'Ana Compradora']);
        $this->raffle = Raffle::factory()
            ->withNumbers([3, 7], Raffle::UNAVAILABLE, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'total_numbers' => 100, 'share_code' => 'moto']);
    }

    private function duplicate(array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->approved()->create($attributes + [
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'amount' => 20,
            'mp_payment_id' => '555',
            'mp_collector_id' => '123',
            'issue' => NumberPayment::ISSUE_DUPLICATE,
            'issue_numbers' => [3, 7],
        ]);
    }

    private function resolveUrl(NumberPayment $payment): string
    {
        return '/admin/sortition/'.$this->raffle->id.'/payments/'.$payment->id.'/resolve';
    }

    private function managePayments(string $query = ''): string
    {
        return '/admin/sortition/'.$this->raffle->id.'/listSortition?tab=payments'.$query;
    }

    public function test_owner_marks_the_issue_as_resolved_and_the_counters_ignore_it(): void
    {
        $payment = $this->duplicate();

        $this->actingAs($this->owner, 'admin')->get('/admin/sortition')->assertSee('1 pagamento com ocorrência');
        $this->actingAs($this->owner, 'admin')->get($this->managePayments())->assertSee('action="'.e(url($this->resolveUrl($payment))).'"', false);

        $this->actingAs($this->owner, 'admin')
            ->post($this->resolveUrl($payment))
            ->assertRedirect(url($this->managePayments('&status=payment_issue_resolved')));

        $payment->refresh();
        $this->assertNotNull($payment->issue_resolved_at);
        $this->assertSame($this->owner->id, $payment->issue_resolved_by);
        $this->assertSame(NumberPayment::ISSUE_DUPLICATE, $payment->issue);

        $this->actingAs($this->owner, 'admin')->get('/admin/sortition')->assertDontSee('pagamento com ocorrência');
        $this->actingAs($this->owner, 'admin')->get('/admin')->assertDontSee('pagamento Mercado Pago precisa da sua atenção');
        $this->actingAs($this->owner, 'admin')
            ->get($this->managePayments('&payments=issues'))
            ->assertSee(__('admin.manage.payments.no_attention_title'));
        $this->actingAs($this->owner, 'admin')
            ->get($this->managePayments())
            ->assertSee('Pago em dobro')
            ->assertSee('Resolvida em '.now()->format('d/m/Y'))
            ->assertDontSee($this->resolveUrl($payment));
    }

    public function test_another_owner_cannot_resolve_the_issue(): void
    {
        $payment = $this->duplicate();
        $intruder = Customer::factory()->create();

        $this->actingAs($intruder, 'admin')->post($this->resolveUrl($payment))->assertNotFound();

        $this->assertNull($payment->fresh()->issue_resolved_at);
    }

    public function test_new_issue_on_the_same_payment_reopens_it(): void
    {
        $payment = $this->duplicate(['issue_resolved_at' => now()->subDay(), 'issue_resolved_by' => $this->owner->id]);
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response([
            'id' => 555,
            'status' => 'refunded',
            'status_detail' => 'refunded',
            'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => 20,
            'currency_id' => 'BRL',
            'collector_id' => 123,
        ])]);

        $synced = app(NumberPaymentSync::class)->sync($payment)->fresh();

        $this->assertSame(NumberPayment::ISSUE_REFUNDED_AFTER_APPROVAL, $synced->issue);
        $this->assertNull($synced->issue_resolved_at);
        $this->assertNull($synced->issue_resolved_by);
        $this->actingAs($this->owner, 'admin')->get('/admin/sortition')->assertSee('1 pagamento com ocorrência');
    }

    public function test_the_same_issue_reapplied_by_a_webhook_retry_stays_resolved(): void
    {
        $payment = $this->duplicate([
            'status' => NumberPayment::STATUS_REJECTED,
            'paid_at' => null,
            'issue' => NumberPayment::ISSUE_AMOUNT_MISMATCH,
            'issue_numbers' => null,
            'issue_resolved_at' => now()->subDay(),
        ]);
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response([
            'id' => 555,
            'status' => 'approved',
            'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => 5,
            'currency_id' => 'BRL',
            'collector_id' => 123,
        ])]);

        $synced = app(NumberPaymentSync::class)->sync($payment)->fresh();

        $this->assertSame(NumberPayment::ISSUE_AMOUNT_MISMATCH, $synced->issue);
        $this->assertNotNull($synced->issue_resolved_at);
    }

    public function test_resolving_an_already_resolved_issue_changes_nothing(): void
    {
        $resolvedAt = now()->subDay()->startOfSecond();
        $payment = $this->duplicate(['issue_resolved_at' => $resolvedAt]);

        $this->actingAs($this->owner, 'admin')
            ->post($this->resolveUrl($payment))
            ->assertRedirect(url($this->managePayments('&status=payment_issue_not_open')));

        $this->assertTrue($payment->fresh()->issue_resolved_at->equalTo($resolvedAt));
    }

    public function test_payments_tab_shows_the_automatic_release(): void
    {
        NumberPayment::factory()->create([
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'status' => NumberPayment::STATUS_EXPIRED,
            'numbers' => [12],
            'amount' => 10,
            'mp_collector_id' => '123',
            'released_at' => now(),
        ]);

        $this->actingAs($this->owner, 'admin')
            ->get($this->managePayments())
            ->assertSee('Reserva liberada automaticamente em');
    }
}
