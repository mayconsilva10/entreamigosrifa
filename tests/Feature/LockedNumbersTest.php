<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\RaffleNumbers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Números travados por pagamento em andamento (Pix/Checkout Pro pendente) e regras de entrada:
 * o colaborador não solta, o dono não cancela, reset/exclusão não apagam dinheiro recebido
 * e o Pix automático só aparece com rifa em andamento e em reais.
 */
class LockedNumbersTest extends TestCase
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
            ->withNumbers([3, 7, 9], Raffle::RESERVED, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'share_code' => 'moto']);
    }

    /** @param  array<string, mixed>  $attributes */
    private function payment(array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->pending()->create($attributes + [
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'amount' => 20,
            'mp_payment_id' => '555',
        ]);
    }

    private function situation(int $number): ?string
    {
        return $this->raffle->takenNumbers()->where('number', $number)->value('situation');
    }

    private function toggle(int $number): array
    {
        return $this->actingAs($this->buyer, 'website')
            ->postJson("/api/v1/setNumberCustomer/moto/{$this->buyer->id}", ['id' => $number])
            ->assertOk()
            ->json();
    }

    private function raffleData(): array
    {
        $html = $this->actingAs($this->buyer, 'website')->get('/share/moto')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/window\.__RAFFLE__ = (\{.*\});/', $html, $match));

        return json_decode($match[1], true);
    }

    public function test_locked_numbers_are_only_from_live_pending_payments(): void
    {
        $other = Customer::factory()->create();
        $this->payment();
        $this->payment(['mp_payment_id' => '556', 'numbers' => [20], 'expires_at' => now()->subMinute()]);
        $this->payment(['mp_payment_id' => '557', 'numbers' => [21], 'status' => NumberPayment::STATUS_SUPERSEDED]);
        $this->payment(['mp_payment_id' => '558', 'numbers' => [22], 'customer_id' => $other->id]);

        $numbers = app(RaffleNumbers::class);

        $this->assertSame([3, 7], $numbers->lockedNumbers($this->raffle, $this->buyer->id));
        $this->assertSame([3, 7, 22], $numbers->lockedNumbers($this->raffle));
        $this->assertSame([], $numbers->lockedNumbers($this->raffle, []));
    }

    public function test_buyer_cannot_release_a_number_in_a_pending_payment(): void
    {
        $this->payment();

        $response = $this->toggle(3);

        $this->assertSame(2, $response['status']);
        $this->assertSame(__('raffle.number_locked_payment', ['number' => 3]), $response['msg']);
        $this->assertSame(Raffle::RESERVED, $this->situation(3));

        $this->assertSame(1, $this->toggle(9)['status']);
        $this->assertNull($this->situation(9));
    }

    public function test_buyer_can_release_after_the_payment_expires(): void
    {
        $this->payment(['expires_at' => now()->subMinute()]);

        $this->assertSame(1, $this->toggle(3)['status']);
        $this->assertNull($this->situation(3));
    }

    public function test_owner_cancel_skips_locked_numbers_and_explains_why(): void
    {
        $this->payment();

        $this->actingAs($this->owner, 'admin')
            ->postJson('/admin/sortition/'.$this->raffle->id.'/cancelNumbersCustomers', ['customers' => [$this->buyer->id]])
            ->assertOk()
            ->assertJson(['status' => 'success', 'changed' => 1, 'locked' => [3, 7]])
            ->assertJsonFragment(['message' => trans_choice('admin.manage.toast.cancelled', 1, ['count' => 1]).' '.trans_choice('admin.manage.toast.locked_payment', 2, ['numbers' => '3, 7'])]);

        $this->assertSame(Raffle::RESERVED, $this->situation(3));
        $this->assertSame(Raffle::RESERVED, $this->situation(7));
        $this->assertNull($this->situation(9));
    }

    public function test_owner_cancel_with_only_locked_numbers_is_refused(): void
    {
        $this->payment(['numbers' => [3, 7, 9], 'amount' => 30]);

        $this->actingAs($this->owner, 'admin')
            ->postJson('/admin/sortition/'.$this->raffle->id.'/cancelNumbersCustomers', ['customers' => [$this->buyer->id]])
            ->assertStatus(409)
            ->assertJson(['status' => 'error', 'locked' => [3, 7, 9]]);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/sortition/'.$this->raffle->id.'/cancelNumbersCustomers', ['idCustomer' => $this->buyer->id])
            ->assertRedirect('/admin/sortition/'.$this->raffle->id.'/listSortition?status=numbers_locked_payment');

        $this->assertSame(3, $this->raffle->takenNumbers()->where('situation', Raffle::RESERVED)->count());
    }

    public function test_manual_confirmation_is_allowed_and_a_later_approval_does_not_duplicate(): void
    {
        $payment = $this->payment();

        $this->actingAs($this->owner, 'admin')
            ->postJson('/admin/sortition/'.$this->raffle->id.'/confirmNumbersCustomers', ['customers' => [$this->buyer->id]])
            ->assertOk()
            ->assertJson(['status' => 'success', 'changed' => 3]);

        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response([
            'id' => 555, 'status' => 'approved', 'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => 20, 'currency_id' => 'BRL', 'collector_id' => 123,
        ])]);

        $this->postJson('/webhooks/mercadopago/owner/'.$this->owner->id, ['type' => 'payment', 'data' => ['id' => '555']])->assertOk();

        $payment->refresh();
        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->status);
        $this->assertNull($payment->issue);
        $this->assertSame(3, $this->raffle->takenNumbers()->where('situation', Raffle::UNAVAILABLE)->count());
    }

    public function test_quantity_change_is_blocked_while_there_are_live_payments(): void
    {
        $raffle = Raffle::factory()->awaitingPayment()->create(['customer_id' => $this->owner->id, 'total_numbers' => 100]);
        NumberPayment::factory()->approved()->create(['raffle_id' => $raffle->id, 'customer_id' => $this->buyer->id, 'numbers' => [5]]);

        $this->actingAs($this->owner, 'admin')
            ->post("/admin/sortition/{$raffle->id}/edit", ['title' => 'Novo', 'price' => '10,00', 'generated_numbers' => 200])
            ->assertRedirect("/admin/sortition/{$raffle->id}/edit?status=numbers_locked_payments");

        $this->assertSame(100, (int) $raffle->fresh()->total_numbers);
        $this->assertFalse(app(RaffleNumbers::class)->reset($raffle));
    }

    public function test_raffle_with_live_payments_cannot_be_deleted(): void
    {
        $raffle = Raffle::factory()->awaitingPayment()->create(['customer_id' => $this->owner->id]);
        NumberPayment::factory()->pending()->create(['raffle_id' => $raffle->id, 'customer_id' => $this->buyer->id, 'numbers' => [5]]);

        $this->actingAs($this->owner, 'admin')
            ->post('/admin/sortition/delete', ['idDeleteSortition' => $raffle->id])
            ->assertRedirect('/admin/sortition?status=numbers_locked_payments');

        $this->assertModelExists($raffle);
        $this->assertSame(1, NumberPayment::query()->where('raffle_id', $raffle->id)->count());
    }

    public function test_release_orphans_keeps_paid_numbers_of_approved_payments(): void
    {
        NumberPayment::factory()->approved()->create(['raffle_id' => $this->raffle->id, 'customer_id' => $this->buyer->id, 'numbers' => [3, 7], 'mp_payment_id' => '555']);
        $this->raffle->takenNumbers()->whereIn('number', [3, 7])->update(['situation' => Raffle::UNAVAILABLE]);
        $this->buyer->delete();

        $released = app(RaffleNumbers::class)->releaseOrphans($this->raffle);

        $this->assertSame(1, $released);
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(3));
        $this->assertSame(Raffle::UNAVAILABLE, $this->situation(7));
        $this->assertNull($this->situation(9));
    }

    public function test_automatic_pix_is_offered_only_for_active_brl_raffles(): void
    {
        $this->assertSame(url('/checkout/moto/pix'), $this->raffleData()['endpoints']['pix']);

        $this->raffle->update(['currency' => 'USD']);

        $data = $this->raffleData();
        $this->assertNull($data['endpoints']['pix']);
        $this->assertNull($data['endpoints']['mercadoPago']);

        $mine = $this->actingAs($this->buyer, 'website')->getJson('/share/moto/mine')->assertOk()->json();
        $this->assertNotNull($mine['pix_html']);
    }
}
