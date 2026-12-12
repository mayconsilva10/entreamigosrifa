<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Services\MercadoPago;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tarifa de liberação: números × tarifa por número, limitada a um teto (% do valor total da rifa, só em BRL)
 * e nunca abaixo do mínimo por rifa. Valores da tabela platform_settings têm prioridade sobre config/rifa.php.
 */
class ReleaseFeeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'rifa.price_per_number' => 0.10,
            'rifa.release_fee_minimum' => 5.00,
            'rifa.release_fee_cap_percent' => 5,
        ]);
    }

    /** @return array<string, array{0: int, 1: float, 2: string, 3: float}> */
    public static function feeCases(): array
    {
        return [
            'mínimo em rifa pequena' => [20, 5.00, 'BRL', 5.00],
            'tarifa normal' => [100, 50.00, 'BRL', 10.00],
            'tarifa normal média' => [1000, 10.00, 'BRL', 100.00],
            'teto em bilhete barato' => [10000, 1.00, 'BRL', 500.00],
            'teto em bilhete muito barato' => [10000, 0.50, 'BRL', 250.00],
            'mínimo vence o teto' => [50, 1.00, 'BRL', 5.00],
            'sem teto em outra moeda' => [10000, 1.00, 'USD', 1000.00],
            'sem preço não há teto' => [1000, 0.00, 'BRL', 100.00],
        ];
    }

    #[DataProvider('feeCases')]
    public function test_release_fee_applies_minimum_and_cap(int $numbers, float $price, string $currency, float $expected): void
    {
        $this->assertSame($expected, PlatformSetting::releaseFee($numbers, $price, $currency));
    }

    public function test_limits_can_be_disabled(): void
    {
        config(['rifa.release_fee_minimum' => 0, 'rifa.release_fee_cap_percent' => 0]);

        $this->assertSame(2.00, PlatformSetting::releaseFee(20, 5.00, 'BRL'));
        $this->assertSame(1000.00, PlatformSetting::releaseFee(10000, 1.00, 'BRL'));
    }

    public function test_platform_settings_row_overrides_config(): void
    {
        PlatformSetting::query()->create(['price_per_number' => 0.20, 'release_fee_minimum' => 10, 'release_fee_cap_percent' => 2]);

        $this->assertSame(10.00, PlatformSetting::releaseFee(20, 5.00, 'BRL'));
        $this->assertSame(200.00, PlatformSetting::releaseFee(10000, 1.00, 'BRL'));
    }

    public function test_checkout_charges_capped_total_and_explains_adjustment(): void
    {
        config(['services.mercadopago.access_token' => 'TEST-token']);
        Http::fake([
            'api.mercadopago.com/v1/payments/search*' => Http::response(['results' => []]),
            'api.mercadopago.com/v1/payments' => Http::response([]),
            'api.mercadopago.com/checkout/preferences' => Http::response(['id' => 'PREF-1']),
        ]);
        $owner = Customer::factory()->create();
        $raffle = Raffle::factory()->awaitingPayment()->create([
            'customer_id' => $owner->id, 'total_numbers' => 10000, 'number_price' => 1, 'currency' => 'BRL',
        ]);

        $this->actingAs($owner, 'admin')
            ->get('/admin/'.$raffle->id.'/checkout')
            ->assertOk()
            ->assertSee('R$ 500,00')
            ->assertSee('Limitado a 5% do valor total da rifa');

        $this->assertSame(500.00, MercadoPago::releaseAmount($raffle));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/payments') && $request['transaction_amount'] === 500.0);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/checkout/preferences')
            && $request['items'][0]['quantity'] === 1
            && $request['items'][0]['unit_price'] === 500.0);
    }

    public function test_checkout_explains_minimum(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        $owner = Customer::factory()->create();
        $raffle = Raffle::factory()->awaitingPayment()->create(['customer_id' => $owner->id, 'total_numbers' => 20, 'number_price' => 5]);

        $this->actingAs($owner, 'admin')
            ->get('/admin/'.$raffle->id.'/checkout')
            ->assertOk()
            ->assertSee('Valor mínimo por rifa (R$ 5,00)');
    }

    public function test_raffle_form_and_landing_receive_fee_rule(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        $owner = Customer::factory()->create();
        $expected = ['fee' => 0.10, 'feeMinimum' => 5.0, 'feeCapPercent' => 5.0, 'feeCurrency' => 'BRL'];

        $form = $this->actingAs($owner, 'admin')->get('/admin/sortition/create')->getContent();
        preg_match('#<script type="application/json" id="adm-raffle-form-data">(.+?)</script>#s', $form, $match);
        $this->assertEquals($expected, array_intersect_key(json_decode($match[1], true), $expected));

        $landing = $this->get('/')->assertSee('A taxa tem valor mínimo de R$ 5,00 por rifa e nunca passa de 5% do valor total dos números.')->getContent();
        preg_match('#<script type="application/json" id="st-data">(.*?)</script>#s', $landing, $match);
        $this->assertEquals($expected, array_intersect_key(json_decode($match[1], true), $expected));
    }
}
