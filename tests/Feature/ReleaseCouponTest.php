<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\MercadoPago;
use App\Services\Platform\PlatformRaffleActions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Cupom de desconto aplicado pelo dono na tela de pagamento da liberação: muda o valor cobrado no Mercado Pago,
 * respeita desativação, validade e limite de usos, e libera a rifa sem cobrança quando cobre toda a tarifa.
 */
class ReleaseCouponTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config([
            'services.mercadopago.access_token' => 'PLATFORM-TOKEN',
            'rifa.price_per_number' => 0.10,
            'rifa.release_fee_minimum' => 0,
            'rifa.release_fee_cap_percent' => 0,
        ]);

        $this->owner = Customer::factory()->create();
        $this->raffle = Raffle::factory()->awaitingPayment()->for($this->owner)->create(['total_numbers' => 100]);
    }

    private function fakeMercadoPago(): void
    {
        Http::fake([
            'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => []]),
            'api.mercadopago.com/v1/payments' => Http::response(['id' => 1, 'point_of_interaction' => ['transaction_data' => ['qr_code' => 'PIX', 'qr_code_base64' => 'AAA']]]),
            'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'PREF-1']),
        ]);
    }

    private function applyCoupon(string $code): TestResponse
    {
        return $this->actingAs($this->owner, 'admin')->post('/admin/'.$this->raffle->id.'/checkout/coupon', ['code' => $code]);
    }

    public function test_percent_coupon_lowers_the_amount_charged_in_mercado_pago(): void
    {
        Coupon::factory()->percent(25)->create(['code' => 'LANCAMENTO']);
        $this->fakeMercadoPago();

        $this->applyCoupon(' lancamento ')
            ->assertRedirect('/admin/'.$this->raffle->id.'/checkout')
            ->assertSessionHas('toast', ['success', __('admin.checkout.coupon.applied')]);

        $this->assertSame(7.5, MercadoPago::releaseAmount($this->raffle->fresh()));

        $this->actingAs($this->owner, 'admin')->get('/admin/'.$this->raffle->id.'/checkout')
            ->assertOk()
            ->assertSee('LANCAMENTO')
            ->assertSee(__('admin.checkout.coupon.remove'));

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.mercadopago.com/v1/payments'
            && $request['transaction_amount'] === 7.5);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/checkout/preferences')
            && $request['items'][0]['unit_price'] === 7.5);
    }

    public function test_fixed_coupon_never_goes_below_zero_and_full_discount_releases_without_mercado_pago(): void
    {
        Coupon::factory()->fixed(50)->create(['code' => 'GRATIS']);
        Http::fake();

        $this->applyCoupon('GRATIS')->assertRedirect('/admin/sortition?status=coupon_released');

        Http::assertNothingSent();
        $raffle = $this->raffle->fresh();
        $this->assertSame(Raffle::STATUS_ACTIVE, $raffle->status);

        $transaction = Transaction::query()->where('raffle_id', $raffle->id)->sole();
        $this->assertSame(PlatformRaffleActions::GATEWAY_MANUAL, $transaction->gateway);
        $this->assertSame('approved', $transaction->status);
        $payload = json_decode($transaction->payload, true);
        $this->assertSame(PlatformRaffleActions::KIND_COUPON, $payload['kind']);
        $this->assertSame(0, $payload['transaction_amount']);
        $this->assertSame('GRATIS', $payload['coupon_code']);
    }

    public function test_unusable_coupons_are_refused_and_nothing_changes(): void
    {
        Coupon::factory()->disabled()->create(['code' => 'DESLIGADO']);
        Coupon::factory()->expired()->create(['code' => 'VENCIDO']);
        $full = Coupon::factory()->maxUses(1)->create(['code' => 'UMAVEZ']);
        Raffle::factory()->for(Customer::factory())->create(['coupon_id' => $full->id]);

        foreach (['NAOEXISTE' => 'invalid', 'DESLIGADO' => 'disabled', 'VENCIDO' => 'expired', 'UMAVEZ' => 'exhausted'] as $code => $error) {
            $this->applyCoupon($code)
                ->assertRedirect('/admin/'.$this->raffle->id.'/checkout')
                ->assertSessionHas('toast', ['danger', __('admin.checkout.coupon.errors.'.$error)]);
        }

        $this->assertNull($this->raffle->fresh()->coupon_id);
    }

    public function test_disabled_coupon_stops_discounting_and_can_be_removed(): void
    {
        $coupon = Coupon::factory()->percent(50)->create(['code' => 'METADE']);
        $this->applyCoupon('METADE');
        $this->assertSame(5.0, MercadoPago::releaseAmount($this->raffle->fresh()));

        $coupon->forceFill(['disabled_at' => now()])->save();
        $this->assertSame(10.0, MercadoPago::releaseAmount($this->raffle->fresh()));

        $this->fakeMercadoPago();
        $this->actingAs($this->owner, 'admin')->get('/admin/'.$this->raffle->id.'/checkout')
            ->assertOk()
            ->assertSee(__('admin.checkout.coupon.no_longer_valid'));

        $this->actingAs($this->owner, 'admin')->post('/admin/'.$this->raffle->id.'/checkout/coupon/remove')
            ->assertRedirect('/admin/'.$this->raffle->id.'/checkout');
        $this->assertNull($this->raffle->fresh()->coupon_id);
    }

    public function test_owner_cannot_apply_a_coupon_to_someone_elses_or_already_released_raffle(): void
    {
        Coupon::factory()->create(['code' => 'DEZ']);
        $other = Raffle::factory()->awaitingPayment()->for(Customer::factory())->create();
        $released = Raffle::factory()->for($this->owner)->create();

        $this->actingAs($this->owner, 'admin')->post('/admin/'.$other->id.'/checkout/coupon', ['code' => 'DEZ'])->assertRedirect('/admin/sortition');
        $this->actingAs($this->owner, 'admin')->post('/admin/'.$released->id.'/checkout/coupon', ['code' => 'DEZ'])->assertRedirect('/admin/sortition');

        $this->assertNull($other->fresh()->coupon_id);
        $this->assertNull($released->fresh()->coupon_id);
    }
}
