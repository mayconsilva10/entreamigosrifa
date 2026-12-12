<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Landing (/) com o simulador "monte sua rifa": layout próprio (sem Bootstrap/jQuery), textos traduzidos,
 * tarifa real por número e contrato JSON lido pelo resources/js/site.js.
 */
class HomePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_landing_renders_simulator_without_legacy_assets(): void
    {
        config(['rifa.price_per_number' => 0.10]);

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('x-data="landing"', $html);
        $this->assertStringContainsString('id="builder"', $html);
        $this->assertStringContainsString('x-data="phone(\'demo\')"', $html);
        $this->assertStringContainsString('x-data="phone(\'builder\')"', $html);
        $this->assertStringContainsString('Sua rifa no ar', $html);
        $this->assertStringContainsString('R$ 0,10', $html);
        $this->assertStringNotContainsString('jquery.min.js', $html);
        $this->assertStringNotContainsString('bootstrap.min.css', $html);
        $this->assertStringNotContainsString('BootstrapMade', $html);
        $this->assertStringNotContainsString('{{', $html);
    }

    public function test_landing_data_contract(): void
    {
        $html = $this->get('/')->getContent();

        preg_match('#<script type="application/json" id="st-data">(.*?)</script>#s', $html, $match);
        $data = json_decode($match[1] ?? '', true);

        $this->assertIsArray($data);
        $this->assertSame(url('/admin/sortition/create'), $data['createUrl']);
        $this->assertSame('BRL', $data['currency']);
        $this->assertSame(100000, $data['numbersMax']);
        $this->assertNotEmpty($data['i18n']['ideas']);
        $this->assertArrayHasKey('strategy_balanced', $data['i18n']);
    }

    public function test_pricing_table_uses_platform_fee(): void
    {
        config(['rifa.price_per_number' => 0.25]);

        $this->get('/')
            ->assertSee('R$ 0,25')
            ->assertSee('R$ 25,00') // 100 números
            ->assertSee('R$ 2.500,00'); // 10.000 números
    }

    public function test_landing_in_english(): void
    {
        $this->get('/?lang=en')
            ->assertOk()
            ->assertSee('Your raffle live')
            ->assertSee('Frequently asked questions')
            ->assertSee('lang="en"', false);
    }

    public function test_login_link_points_to_panel_when_signed_in(): void
    {
        $this->get('/')->assertSee('href="'.url('/admin/login?tab=login').'"', false);

        $owner = Customer::factory()->create();
        $this->actingAs($owner, 'admin')->get('/')->assertSee('href="'.url('/admin').'"', false)->assertSee('Meu painel');
    }
}
