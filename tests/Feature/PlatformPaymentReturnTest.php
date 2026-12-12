<?php

namespace Tests\Feature;

use App\Models\Raffle;
use App\Services\ReleaseFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Retorno do Checkout Pro da publicação da rifa (pagamento à plataforma): o status vem da API e só ativa
 * rifa que ainda aguarda pagamento.
 */
class PlatformPaymentReturnTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.mercadopago.access_token' => 'PLATFORM-TOKEN']);
    }

    private function fakeApprovedPayment(Raffle $raffle): void
    {
        Http::fake(['api.mercadopago.com/v1/payments/900' => Http::response([
            'id' => 900,
            'status' => 'approved',
            'external_reference' => (string) $raffle->id,
            'transaction_amount' => ReleaseFee::amount($raffle),
            'currency_id' => 'BRL',
        ])]);
    }

    public function test_approved_payment_activates_a_raffle_awaiting_payment(): void
    {
        $raffle = Raffle::factory()->awaitingPayment()->create();
        $this->fakeApprovedPayment($raffle);

        $this->get('/admin/payments/notificationMp?redirectPage=adminPanel&payment_id=900&external_reference='.$raffle->id)
            ->assertRedirect('/admin/sortition?status=mp_approved');

        $this->assertSame(Raffle::STATUS_ACTIVE, (int) $raffle->fresh()->status);
    }

    public function test_reopening_the_return_url_does_not_reactivate_a_finished_raffle(): void
    {
        $raffle = Raffle::factory()->create(['status' => Raffle::STATUS_FINISHED]);
        $this->fakeApprovedPayment($raffle);

        $this->get('/admin/payments/notificationMp?redirectPage=adminPanel&payment_id=900&external_reference='.$raffle->id)
            ->assertRedirect('/admin/sortition?status=mp_approved');

        $this->assertSame(Raffle::STATUS_FINISHED, (int) $raffle->fresh()->status);
    }
}
