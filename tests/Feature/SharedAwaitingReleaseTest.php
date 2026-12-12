<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Página pública de rifa ainda não liberada: card "em preparação" sem gerar Pix nem Checkout Pro;
 * só o dono logado no painel recebe o botão para o checkout da liberação.
 */
class SharedAwaitingReleaseTest extends TestCase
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
        Http::fake(['api.mercadopago.com/v1/payments/search*' => Http::response(['results' => []])]);

        $this->owner = Customer::factory()->create();
        $this->raffle = Raffle::factory()->awaitingPayment()->for($this->owner)->create();
    }

    public function test_visitor_sees_waiting_card_without_payment_or_owner_button(): void
    {
        $this->get('/share/'.$this->raffle->share_code)
            ->assertOk()
            ->assertSee('data-raffle-awaiting', false)
            ->assertSee(__('raffle.awaiting_text'))
            ->assertSee(__('raffle.awaiting_owner_link'))
            ->assertDontSee(__('raffle.awaiting_owner_button'))
            ->assertDontSee('sdk.mercadopago.com', false);

        // Uma busca pela referência nova ("rl:{id}") e outra pelo id puro das cobranças antigas do Mercado Pago
        Http::assertSentCount(2);
    }

    public function test_owner_logged_in_panel_gets_button_to_release_checkout(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->get('/share/'.$this->raffle->share_code)
            ->assertOk()
            ->assertSee(__('raffle.awaiting_owner_text'))
            ->assertSee(__('raffle.awaiting_owner_button'))
            ->assertSee(url('/admin/'.$this->raffle->id.'/checkout'), false);
    }
}
