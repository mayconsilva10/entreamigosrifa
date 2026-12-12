<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SharedRafflePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /** @return array<string, mixed> */
    private function raffleDataFrom(string $html): array
    {
        $this->assertSame(1, preg_match('/window\.__RAFFLE__ = (\{.*\});/', $html, $match));

        return json_decode($match[1], true);
    }

    public function test_page_exposes_compact_grid_status_for_the_client(): void
    {
        $visitor = Customer::factory()->create();
        $other = Customer::factory()->create();
        $raffle = Raffle::factory()
            ->withNumbers([2], Raffle::RESERVED, $visitor->id)
            ->withNumbers([3], Raffle::UNAVAILABLE, $other->id)
            ->create(['total_numbers' => 5, 'number_price' => 2.5]);

        $html = $this->actingAs($visitor, 'website')->get("/share/{$raffle->share_code}")->assertOk()->getContent();
        $data = $this->raffleDataFrom($html);

        $this->assertSame('DRUDD', $data['status']);
        $this->assertSame([2], $data['mine']['reserved']);
        $this->assertEquals(2.5, $data['price']);
        $this->assertSame($visitor->id, $data['customer']['id']);
        $this->assertSame(url("/api/v1/reserveNumbers/{$raffle->share_code}"), $data['endpoints']['reserve']);
    }

    public function test_large_raffle_ships_one_status_character_per_number(): void
    {
        $raffle = Raffle::factory()->create(['total_numbers' => 10000]);

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();
        $data = $this->raffleDataFrom($html);

        $this->assertSame(10000, $data['total']);
        $this->assertSame(str_repeat('D', 10000), $data['status']);
        $this->assertLessThan(50, substr_count($html, 'class="rf-num"'), 'a grade deve ser montada no cliente, não no HTML');
    }

    public function test_guest_sees_new_layout_without_forced_registration_or_tabs(): void
    {
        $raffle = Raffle::factory()->create();

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();

        $this->assertStringContainsString('x-data="raffleGrid"', $html);
        $this->assertStringContainsString('x-data="raffleCheckout"', $html);
        $this->assertStringContainsString('Escolha ao menos 1 número', $html);
        $this->assertStringNotContainsString('id="fastRegister"', $html);
        $this->assertStringNotContainsString('modal-backdrop', $html);
        $this->assertStringNotContainsString('nav-tabs', $html);
        $this->assertNull($this->raffleDataFrom($html)['customer']);
        $this->assertStringNotContainsString('{{', $html);
    }

    public function test_smartphone_gets_its_own_mobile_layout(): void
    {
        $raffle = Raffle::factory()->create();
        $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

        $html = $this->withHeader('User-Agent', $iphone)->get("/share/{$raffle->share_code}")->assertOk()->getContent();

        $this->assertStringContainsString('<body class="rf-mobile">', $html);
        $this->assertStringContainsString('class="rf-m-appbar"', $html);
        $this->assertStringContainsString('x-data="raffleGrid"', $html);
        $this->assertStringContainsString('x-data="raffleCheckout"', $html);
        $this->assertSame($raffle->share_code, $this->raffleDataFrom($html)['shareCode']);
        $this->assertStringNotContainsString('{{', $html);
    }

    public function test_mobile_layout_uses_the_demo_phone_progress_block(): void
    {
        $raffle = Raffle::factory()->create(['show_progress' => true]);

        $mobile = $this->get("/share/{$raffle->share_code}?view=mobile")->assertOk()->getContent();
        $desktop = $this->get("/share/{$raffle->share_code}?view=desktop")->assertOk()->getContent();

        $this->assertStringContainsString('class="rf-progress-wrap rf-m-progress"', $mobile);
        $this->assertStringContainsString('class="rf-m-tag"', $mobile);
        $this->assertStringNotContainsString('rf-m-progress', $desktop);
        $this->assertStringContainsString('rf-progress__label', $desktop);
    }

    public function test_raised_amount_counts_only_paid_numbers_and_needs_the_owner_option(): void
    {
        $buyer = Customer::factory()->create();
        $hidden = Raffle::factory()
            ->withNumbers([1, 2], Raffle::UNAVAILABLE, $buyer->id)
            ->create(['total_numbers' => 100, 'number_price' => 10, 'show_progress' => true]);
        $shown = Raffle::factory()
            ->withNumbers([1, 2, 3], Raffle::UNAVAILABLE, $buyer->id)
            ->withNumbers([4, 5], Raffle::RESERVED, $buyer->id)
            ->create(['total_numbers' => 100, 'number_price' => 10, 'show_progress' => true, 'show_raised' => true]);

        $mobile = $this->get("/share/{$shown->share_code}?view=mobile")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<span class="rf-m-progress__right"><strong>R\$\s30,00</strong> arrecadado</span>#u', $mobile);

        $desktop = $this->get("/share/{$shown->share_code}?view=desktop")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#de 100 números · <strong>R\$\s30,00</strong> arrecadado</p>#u', $desktop);

        foreach (['mobile', 'desktop'] as $view) {
            $html = $this->get("/share/{$hidden->share_code}?view={$view}")->assertOk()->getContent();
            $this->assertStringNotContainsString('arrecadado', $html);
        }
        $this->assertStringContainsString('98 disponíveis', $this->get("/share/{$hidden->share_code}?view=mobile")->getContent());
    }

    public function test_android_client_hint_selects_the_mobile_layout(): void
    {
        $raffle = Raffle::factory()->create();

        $this->withHeader('Sec-CH-UA-Mobile', '?1')->get("/share/{$raffle->share_code}")
            ->assertOk()
            ->assertSee('rf-m-appbar', false);
    }

    public function test_desktop_and_tablet_keep_the_default_layout(): void
    {
        $raffle = Raffle::factory()->create();
        $ipad = 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

        $this->get("/share/{$raffle->share_code}")->assertOk()->assertDontSee('rf-m-appbar', false)->assertSee('rf-hero__info', false);
        $this->withHeader('User-Agent', $ipad)->get("/share/{$raffle->share_code}")->assertOk()->assertDontSee('rf-m-appbar', false);
    }

    public function test_view_query_forces_the_layout(): void
    {
        $raffle = Raffle::factory()->create();

        $this->get("/share/{$raffle->share_code}?view=mobile")->assertOk()->assertSee('rf-m-appbar', false);
        $this->withHeader('Sec-CH-UA-Mobile', '?1')->get("/share/{$raffle->share_code}?view=desktop")->assertOk()->assertDontSee('rf-m-appbar', false);
    }

    public function test_grid_shows_skeleton_and_animation_hooks(): void
    {
        $raffle = Raffle::factory()->create();

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();

        $this->assertStringContainsString('rf-grid--skeleton', $html);
        $this->assertStringContainsString('x-show="!ready"', $html);
        $this->assertStringContainsString('@click="pick(n, $el)"', $html);
        $this->assertStringContainsString('shareRaffle(this)', $html);
        $this->assertStringContainsString("'is-urgent': urgent", $html);
    }

    public function test_hero_shows_draw_countdown_and_sold_percentage(): void
    {
        Date::setTestNow('2026-11-21 10:00:00');
        $buyer = Customer::factory()->create();
        $raffle = Raffle::factory()
            ->withNumbers([1, 2, 3], Raffle::UNAVAILABLE, $buyer->id)
            ->withNumbers([4], Raffle::RESERVED, $buyer->id)
            ->create(['total_numbers' => 10, 'draw_date' => '2026-11-24 20:00:00']);

        $this->get("/share/{$raffle->share_code}")
            ->assertOk()
            ->assertSee('em 3 dias')
            ->assertSee('40% vendido');
    }

    public function test_page_uses_new_microcopy_and_accessibility_hooks(): void
    {
        $raffle = Raffle::factory()
            ->withNumbers([1], Raffle::UNAVAILABLE, Customer::factory()->create()->id)
            ->create(['total_numbers' => 4]);

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();

        $this->assertStringContainsString('Escolha seus números da sorte 🍀', $html);
        $this->assertMatchesRegularExpression('/<strong x-text="counts.D">3<\/strong> de <span x-text="total">4<\/span> ainda disponíveis/', $html);
        $this->assertStringContainsString('Surpresinha', $html);
        $this->assertStringContainsString('role="tablist" aria-label="Como escolher seus números"', $html);
        $this->assertStringContainsString('Escolher', $html);
        $this->assertStringNotContainsString('Disponíveis <span', $html);
        $this->assertStringContainsString('Só falta seu WhatsApp para reservar seus números', $html);
        $this->assertStringContainsString('Usamos só para avisar se você ganhar', $html);
        $this->assertStringContainsString('aria-describedby="rf-phone-help"', $html);
        $this->assertStringContainsString('Seus números estão guardados por', $html);
        $this->assertStringContainsString('Compartilhar rifa', $html);
        $this->assertStringContainsString(":aria-pressed=\"state(n) === 'S'\"", $html);
        $this->assertStringContainsString('x-text="liveSummary"', $html);
        $this->assertStringContainsString('<html lang="pt-BR">', $html);
        $this->assertStringNotContainsString('Aleatório', $html);
        $this->assertStringNotContainsString('jquery.min.js', $html);
        $this->assertStringNotContainsString('slick', $html);
    }

    public function test_open_graph_shows_title_price_and_generated_preview_card(): void
    {
        if (! function_exists('imagettftext')) {
            $this->markTestSkipped('GD com FreeType é necessário para gerar o card de prévia.');
        }

        Storage::fake('public');
        $raffle = Raffle::factory()->create([
            'title' => 'Moto 0 km',
            'number_price' => 12.5,
            'photos' => json_encode(['storage/images/raffles/moto.jpg']),
        ]);

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();

        $this->assertStringContainsString('<meta property="og:title" content="Moto 0 km · R$ 12,50" />', $html);
        $this->assertMatchesRegularExpression('/og:description" content="R\$ 12,50 por número · Sorteio:/', $html);
        $this->assertSame(1, preg_match('#<meta property="og:image" content="'.preg_quote(url('storage/og'), '#').'/('.$raffle->id.'-[0-9a-f]{12}\.jpg)" />#', $html, $card));
        Storage::disk('public')->assertExists('og/'.$card[1]);
        $this->assertStringContainsString('<meta property="og:image:width" content="1200" />', $html);
        $this->assertStringContainsString('<meta property="og:image:height" content="630" />', $html);
        $this->assertStringContainsString('<meta property="og:url" content="'.url("/share/{$raffle->share_code}").'" />', $html);
        $this->assertStringContainsString('twitter:card', $html);
    }

    public function test_page_ships_the_raffle_model_and_options_to_the_client(): void
    {
        Date::setTestNow('2026-11-21 10:00:00');
        $visitor = Customer::factory()->create(['email' => null]);
        $raffle = Raffle::factory()
            ->withLimits(2, 10)
            ->withExpiration(60)
            ->withNumbers([3], Raffle::RESERVED, $visitor->id)
            ->create(['require_email' => true, 'allow_random' => false, 'total_numbers' => 50]);

        $data = $this->raffleDataFrom($this->actingAs($visitor, 'website')->get("/share/{$raffle->share_code}")->assertOk()->getContent());

        $this->assertSame('pick', $data['mode']);
        $this->assertFalse($data['allowRandom']);
        $this->assertSame(2, $data['minPerOrder']);
        $this->assertSame(10, $data['maxPerOrder']);
        $this->assertTrue($data['requireEmail']);
        $this->assertTrue($data['showProgress']);
        $this->assertSame(60, $data['reservationMinutes']);
        $this->assertSame(Date::parse('2026-11-21 11:00:00')->toIso8601String(), $data['reservationExpiresAt']);
        $this->assertFalse($data['customer']['hasEmail']);
        $this->assertSame(url("/api/v1/reserveRandom/{$raffle->share_code}"), $data['endpoints']['reserveRandom']);
    }

    public function test_default_raffle_keeps_grid_lucky_tab_and_progress(): void
    {
        $raffle = Raffle::factory()->create();

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();
        $data = $this->raffleDataFrom($html);

        $this->assertStringContainsString('id="rf-panel-pick"', $html);
        $this->assertStringContainsString('id="rf-panel-lucky"', $html);
        $this->assertStringContainsString('role="tablist"', $html);
        $this->assertStringContainsString('rf-progress-wrap', $html);
        $this->assertTrue($data['allowRandom']);
        $this->assertNull($data['reservationExpiresAt']);
        $this->assertSame(1, $data['minPerOrder']);
    }

    public function test_random_mode_shows_only_the_quantity_panel(): void
    {
        $raffle = Raffle::factory()->randomMode()->create();

        foreach (['desktop', 'mobile'] as $view) {
            $html = $this->get("/share/{$raffle->share_code}?view={$view}")->assertOk()->getContent();

            $this->assertStringContainsString('id="rf-panel-lucky"', $html);
            $this->assertStringContainsString('Quantos números você quer?', $html);
            $this->assertStringNotContainsString('id="rf-panel-pick"', $html);
            $this->assertStringNotContainsString('@click="pick(n, $el)"', $html);
            $this->assertStringNotContainsString('role="tablist"', $html);
            $this->assertStringNotContainsString('role="tabpanel"', $html);
            $this->assertSame('random', $this->raffleDataFrom($html)['mode']);
            $this->assertStringNotContainsString('{{', $html);
        }
    }

    public function test_lucky_tab_is_hidden_when_the_raffle_does_not_allow_it(): void
    {
        $raffle = Raffle::factory()->create(['allow_random' => false]);

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();

        $this->assertStringContainsString('id="rf-panel-pick"', $html);
        $this->assertStringContainsString('@click="pick(n, $el)"', $html);
        $this->assertStringNotContainsString('id="rf-panel-lucky"', $html);
        $this->assertStringNotContainsString('role="tablist"', $html);
        $this->assertStringNotContainsString('Surpresinha', $html);
        $this->assertStringNotContainsString('{{', $html);
    }

    public function test_progress_bar_is_not_rendered_when_hidden(): void
    {
        $raffle = Raffle::factory()->create(['show_progress' => false]);

        foreach (['desktop', 'mobile'] as $view) {
            $html = $this->get("/share/{$raffle->share_code}?view={$view}")->assertOk()->getContent();

            $this->assertStringNotContainsString('rf-progress-wrap', $html);
            $this->assertStringNotContainsString('% vendido', $html);
            $this->assertFalse($this->raffleDataFrom($html)['showProgress']);
        }
    }

    public function test_checkout_has_email_step_and_reservation_deadline_hooks(): void
    {
        $raffle = Raffle::factory()->create(['require_email' => true]);

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();

        $this->assertStringContainsString("x-show=\"step === 'email'\"", $html);
        $this->assertStringContainsString('id="rf-email"', $html);
        $this->assertStringContainsString('Esta rifa pede seu e-mail para reservar os números.', $html);
        $this->assertStringContainsString("\$t('reservation_hold', { time: holdLabel })", $html);
        $this->assertStringContainsString('x-show="reservationExpired"', $html);
        $this->assertStringContainsString("\$t('reservation_until', { time: mineDeadline })", $html);
    }

    public function test_pending_reservation_exposes_checkout_endpoints_and_pix(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->withNumbers([7], Raffle::RESERVED, $visitor->id)->create();

        $html = $this->actingAs($visitor, 'website')->get("/share/{$raffle->share_code}")->assertOk()->getContent();
        $data = $this->raffleDataFrom($html);

        $this->assertSame(url("/checkoutFinish/{$raffle->share_code}"), $data['endpoints']['finish']);
        $this->assertSame(url("/checkout/{$raffle->share_code}"), $data['endpoints']['myNumbers']);
        $this->assertNull($data['endpoints']['mercadoPago']);
        $this->assertMatchesRegularExpression('/<template x-ref="initialPix">\s*\S/', $html);
    }
}
