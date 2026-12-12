<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Aba Pagamentos da gestão da rifa: lista só da rifa do dono, "Conferir agora", ocorrências com ação sugerida,
 * pendentes de uma conta Mercado Pago que não é mais a conectada e contadores na lista de rifas e no dashboard.
 */
class RafflePaymentsPanelTest extends TestCase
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
        config(['services.mercadopago.client_id' => 'APP-1', 'services.mercadopago.client_secret' => 'SECRET']);

        $this->owner = Customer::factory()->withMercadoPago(['access_token' => 'OWNER-TOKEN', 'refresh_token' => 'TG-OLD'])->create();
        $this->buyer = Customer::factory()->create(['name' => 'Ana Compradora']);
        $this->raffle = Raffle::factory()
            ->withNumbers([3, 7], Raffle::RESERVED, $this->buyer->id)
            ->create(['customer_id' => $this->owner->id, 'number_price' => 10, 'total_numbers' => 100, 'title' => 'Rifa da Moto', 'share_code' => 'moto']);
    }

    private function payment(array $attributes = []): NumberPayment
    {
        return NumberPayment::factory()->create($attributes + [
            'raffle_id' => $this->raffle->id,
            'customer_id' => $this->buyer->id,
            'numbers' => [3, 7],
            'amount' => 20,
            'gateway_payment_id' => '555',
            'gateway_collector_id' => '123',
        ]);
    }

    private function managePayments(string $query = ''): string
    {
        return '/admin/sortition/'.$this->raffle->id.'/listSortition?tab=payments'.$query;
    }

    private function checkUrl(NumberPayment $payment): string
    {
        return '/admin/sortition/'.$this->raffle->id.'/payments/'.$payment->id.'/check';
    }

    public function test_payments_tab_lists_only_the_payments_of_the_owners_raffle(): void
    {
        $payment = $this->payment();
        $otherOwner = Customer::factory()->create();
        $otherRaffle = Raffle::factory()->create(['customer_id' => $otherOwner->id]);
        NumberPayment::factory()->create([
            'raffle_id' => $otherRaffle->id,
            'customer_id' => Customer::factory()->create(['name' => 'Zeca de Outra Rifa'])->id,
        ]);

        $this->actingAs($this->owner, 'admin')
            ->get($this->managePayments())
            ->assertOk()
            ->assertSee('id="adm-panel-payments"', false)
            ->assertSee('Ana Compradora')
            ->assertSee('data-payment-id="'.$payment->id.'"', false)
            ->assertSee('Conferir agora')
            ->assertSee('action="'.url($this->checkUrl($payment)).'"', false)
            ->assertDontSee('Zeca de Outra Rifa');

        Http::assertNothingSent();
    }

    public function test_another_owner_cannot_see_or_check_the_payments(): void
    {
        $payment = $this->payment();
        $intruder = Customer::factory()->create();

        $this->actingAs($intruder, 'admin')->get($this->managePayments())->assertRedirect('/admin/sortition');
        $this->actingAs($intruder, 'admin')->post($this->checkUrl($payment))->assertNotFound();

        // Pagamento de outra rifa pelo endereço da rifa do dono
        $foreign = NumberPayment::factory()->create(['raffle_id' => Raffle::factory()->create()->id]);
        $this->actingAs($this->owner, 'admin')
            ->post('/admin/sortition/'.$this->raffle->id.'/payments/'.$foreign->id.'/check')
            ->assertNotFound();

        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_check_now_syncs_the_payment_with_mercado_pago(): void
    {
        $payment = $this->payment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response([
            'id' => 555, 'status' => 'approved', 'external_reference' => 'np:'.$payment->id,
            'transaction_amount' => 20, 'currency_id' => 'BRL', 'collector_id' => 123,
        ])]);

        $this->actingAs($this->owner, 'admin')
            ->post($this->checkUrl($payment))
            ->assertRedirect('/admin/sortition/'.$this->raffle->id.'/listSortition?tab=payments&status=payment_checked_approved');

        $this->assertSame(NumberPayment::STATUS_APPROVED, $payment->fresh()->status);
        $this->assertSame(2, RaffleNumber::query()->where('raffle_id', $this->raffle->id)->where('situation', Raffle::UNAVAILABLE)->count());
        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer OWNER-TOKEN'));

        $this->actingAs($this->owner, 'admin')
            ->get('/admin/sortition/'.$this->raffle->id.'/listSortition?tab=payments&status=payment_checked_approved')
            ->assertSee('aprovado no Mercado Pago e baixa feita')
            ->assertDontSee('action="'.url($this->checkUrl($payment)).'"', false);
    }

    public function test_check_now_keeps_the_payment_when_the_api_fails_and_is_throttled(): void
    {
        $payment = $this->payment();
        Http::fake(['api.mercadopago.com/v1/payments/555' => Http::response(['message' => 'internal'], 500)]);

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($this->owner, 'admin')
                ->post($this->checkUrl($payment))
                ->assertRedirect('/admin/sortition/'.$this->raffle->id.'/listSortition?tab=payments&status=payment_checked_unchanged');
        }

        $this->actingAs($this->owner, 'admin')->post($this->checkUrl($payment))->assertStatus(429);
        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);
        Http::assertSentCount(10);
    }

    public function test_issue_shows_a_clear_text_with_the_suggested_action_and_the_issues_filter(): void
    {
        $holder = Customer::factory()->create(['name' => 'João Primeiro']);
        RaffleNumber::query()->create(['raffle_id' => $this->raffle->id, 'number' => 12, 'situation' => Raffle::UNAVAILABLE, 'customer_id' => $holder->id]);
        $this->payment(['status' => NumberPayment::STATUS_APPROVED, 'paid_at' => now(), 'numbers' => [3, 12], 'issue' => NumberPayment::ISSUE_NUMBERS_TAKEN, 'issue_numbers' => [12]]);
        $this->payment([
            'gateway_payment_id' => '777',
            'customer_id' => Customer::factory()->create(['name' => 'Bia Tranquila'])->id,
            'status' => NumberPayment::STATUS_APPROVED,
            'paid_at' => now(),
        ]);

        $this->actingAs($this->owner, 'admin')
            ->get($this->managePayments('&payments=issues'))
            ->assertOk()
            ->assertSee('O número 012 pago por Ana Compradora já era de João Primeiro. Troque o número de Ana Compradora ou estorne o valor no Mercado Pago.')
            ->assertSee('adm-chip__count--danger', false)
            ->assertDontSee('Bia Tranquila');

        $this->actingAs($this->owner, 'admin')
            ->get($this->managePayments())
            ->assertSee('Bia Tranquila')
            ->assertSee('Ana Compradora');

        $this->actingAs($this->owner, 'admin')
            ->get('/admin/sortition')
            ->assertSee('1 pagamento com ocorrência')
            ->assertSee('href="'.e(url('/admin/sortition/'.$this->raffle->id.'/listSortition?tab=payments&payments=issues')).'"', false);

        $this->actingAs($this->owner, 'admin')
            ->get('/admin')
            ->assertSee('1 pagamento Mercado Pago precisa da sua atenção');

        Http::assertNothingSent();
    }

    public function test_pending_payment_from_a_previous_account_is_highlighted_for_manual_check(): void
    {
        GatewayAccount::saveMercadoPago($this->owner, [], ['external_account_id' => '999']);
        $payment = $this->payment(['gateway_collector_id' => '123']);

        $this->actingAs($this->owner, 'admin')
            ->get($this->managePayments('&payments=issues'))
            ->assertOk()
            ->assertSee('Pendente (outra conta)')
            ->assertSee('Este pagamento foi gerado na conta 123 do Mercado Pago, que não está mais conectada')
            ->assertSee('confirme ou cancele a reserva na aba Compradores')
            ->assertDontSee('action="'.url($this->checkUrl($payment)).'"', false);

        $this->actingAs($this->owner, 'admin')
            ->post($this->checkUrl($payment))
            ->assertRedirect('/admin/sortition/'.$this->raffle->id.'/listSortition?tab=payments&status=payment_other_account');

        $this->assertSame(NumberPayment::STATUS_PENDING, $payment->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_switching_account_marks_old_pending_payments_for_manual_check(): void
    {
        $payment = $this->payment(['gateway_collector_id' => null]);
        Http::fake([
            'api.mercadopago.com/oauth/token' => Http::response(['access_token' => 'APP_USR-OTHER', 'refresh_token' => 'TG-OTHER', 'user_id' => 999, 'expires_in' => 15552000]),
            'api.mercadopago.com/v1/payments/555' => Http::response(['message' => 'internal'], 500),
        ]);

        $this->actingAs($this->owner, 'admin')
            ->withSession(['mp_oauth_state' => 'certo'])
            ->get('/admin/customer/mercadopago/callback?code=abc&state=certo')
            ->assertRedirect('/admin/customer/payment?status=mp_connected_other_account');

        $this->assertSame('123', $payment->fresh()->gateway_collector_id);
        $this->assertSame('123', $payment->fresh()->gateway_collector_id);
        $this->assertSame('999', $this->owner->gatewayAccounts()->value('external_account_id'));

        $this->actingAs($this->owner->fresh(), 'admin')
            ->get($this->managePayments())
            ->assertSee('Pendente (outra conta)');
    }

    public function test_payment_created_by_checkout_records_the_connected_account(): void
    {
        Http::fake(['api.mercadopago.com/v1/payments' => Http::response([
            'id' => 9001, 'status' => 'pending', 'date_of_expiration' => now()->addMinutes(31)->toIso8601String(),
            'point_of_interaction' => ['transaction_data' => ['qr_code' => 'PIX', 'qr_code_base64' => 'QUJD']],
        ])]);

        $this->actingAs($this->buyer, 'website')->postJson('/checkout/moto/pix')->assertOk();

        $this->assertSame('123', NumberPayment::query()->sole()->gateway_collector_id);
    }
}
