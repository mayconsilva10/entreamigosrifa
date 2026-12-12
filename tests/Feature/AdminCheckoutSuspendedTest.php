<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Rifa suspensa pela gestão: o dono não paga a tarifa de liberação pelo /admin (sem Pix, sem Checkout Pro,
 * e a verificação de status não libera por um pagamento encontrado).
 */
class AdminCheckoutSuspendedTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['services.mercadopago.access_token' => 'PLATFORM-TOKEN']);

        $this->owner = Customer::factory()->create();
        $this->raffle = Raffle::factory()->awaitingPayment()->suspended('Denúncia')->for($this->owner)->create();
    }

    public function test_checkout_page_redirects_without_creating_pix_or_checkout_pro(): void
    {
        Http::fake();

        $this->actingAs($this->owner, 'admin')
            ->get('/admin/'.$this->raffle->id.'/checkout')
            ->assertRedirect('/admin/sortition?status=release_suspended');

        Http::assertNothingSent();
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $this->raffle->fresh()->status);
    }

    public function test_list_explains_why_payment_is_blocked(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->get('/admin/sortition?status=release_suspended')
            ->assertOk()
            ->assertSee(__('admin.raffles.flash.release_suspended'));
    }

    public function test_status_check_does_not_release_suspended_raffle(): void
    {
        Http::fake();

        $this->actingAs($this->owner, 'admin')
            ->getJson('/admin/'.$this->raffle->id.'/checkout/status')
            ->assertStatus(423)
            ->assertJson(['status' => 'suspended']);

        Http::assertNothingSent();
        $this->assertSame(Raffle::STATUS_AWAITING_PAYMENT, $this->raffle->fresh()->status);
    }

    public function test_reactivated_raffle_can_pay_again(): void
    {
        $this->raffle->reactivate();
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => []])]);

        $this->actingAs($this->owner, 'admin')
            ->getJson('/admin/'.$this->raffle->id.'/checkout/status')
            ->assertOk()
            ->assertJson(['status' => 'pending']);
    }
}
