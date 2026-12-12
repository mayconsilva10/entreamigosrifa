<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Services\MercadoPago;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Rifa suspensa pela gestão: página pública indisponível, sem reserva, Pix nem Checkout Pro; o dono vê o motivo no /admin.
 */
class RaffleSuspensionTest extends TestCase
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
            ->suspended('Denúncia de golpe')
            ->create(['customer_id' => $this->owner->id, 'share_code' => 'moto', 'title' => 'Rifa da Moto']);
    }

    public function test_model_rules(): void
    {
        $raffle = Raffle::factory()->create();
        $this->assertFalse($raffle->isSuspended());
        $this->assertTrue($raffle->isOpenForSale());

        $raffle->suspend('  Motivo  ');
        $this->assertTrue($raffle->fresh()->isSuspended());
        $this->assertSame('Motivo', $raffle->fresh()->suspended_reason);
        $this->assertFalse($raffle->isOpenForSale());
        $this->assertFalse(MercadoPago::isPayableRaffle($raffle));

        $raffle->reactivate();
        $this->assertFalse($raffle->fresh()->isSuspended());
        $this->assertNull($raffle->fresh()->suspended_reason);
        $this->assertTrue(MercadoPago::isPayableRaffle($raffle->fresh()));
    }

    public function test_public_page_shows_unavailable_notice_without_reason_or_numbers(): void
    {
        $html = $this->get('/share/moto')->assertOk()->getContent();

        $this->assertStringContainsString('Rifa indisponível', $html);
        $this->assertStringContainsString('data-raffle-unavailable', $html);
        $this->assertStringNotContainsString('Denúncia de golpe', $html);
        $this->assertStringNotContainsString('__RAFFLE__', $html);
    }

    public function test_reservation_is_refused(): void
    {
        $visitor = Customer::factory()->create();

        $this->actingAs($visitor, 'website')
            ->postJson('/api/v1/reserveNumbers/moto', ['numbers' => [10]])
            ->assertNotFound();
        $this->actingAs($visitor, 'website')
            ->post("/api/v1/setNumberCustomer/moto/{$visitor->id}", ['id' => 11])
            ->assertJson(['status' => 2]);

        $this->assertSame(0, $this->raffle->takenNumbers()->where('customer_id', $visitor->id)->count());
    }

    public function test_pix_and_checkout_pro_are_refused_without_calling_the_gateway(): void
    {
        Http::fake();

        $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix')->assertNotFound();
        $this->actingAs($this->buyer, 'website')->get('/getMercadoPagoCheckOut/moto')->assertRedirect('/share/moto');

        $this->assertSame(0, NumberPayment::query()->count());
        Http::assertNothingSent();
    }

    public function test_my_numbers_does_not_offer_the_owner_pix(): void
    {
        $this->actingAs($this->buyer, 'website')
            ->getJson('/share/moto/mine')
            ->assertOk()
            ->assertJson(['reserved' => [3, 7], 'pix_html' => null, 'pending_payment' => null]);
    }

    public function test_owner_sees_reason_in_admin_and_cannot_assign_numbers(): void
    {
        $html = $this->actingAs($this->owner, 'admin')
            ->get("/admin/sortition/{$this->raffle->id}/listSortition")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Denúncia de golpe', $html);
        $this->assertStringContainsString('suspensa pela plataforma', $html);

        $this->actingAs($this->owner, 'admin')
            ->postJson('/admin/sortition/fastRegisterCustomersNumbers', [
                'codeIDSortition' => $this->raffle->id,
                'numbers' => [20],
                'phone' => '18991234115',
            ])
            ->assertStatus(423);
        $this->assertNull($this->raffle->takenNumbers()->where('number', 20)->first());
    }

    public function test_owner_list_shows_suspended_badge(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->get('/admin/sortition')
            ->assertOk()
            ->assertSee('Suspensa');
    }
}
