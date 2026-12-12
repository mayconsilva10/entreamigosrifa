<?php

namespace Tests\Feature;

use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Páginas internas do site no layout novo da landing: termos, privacidade e "Encontrar uma rifa" (/sortitionListAll).
 */
class SitePagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_terms_page_uses_new_layout_and_real_fee(): void
    {
        config(['rifa.price_per_number' => 0.25]);

        $html = $this->get('/terms-of-service')->assertOk()->getContent();

        $this->assertStringContainsString('x-data="page"', $html);
        $this->assertStringContainsString('<h1 class="st-page-hero__title st-rise" style="--d:1" id="st-page-title">Termos de serviço</h1>', $html);
        $this->assertStringContainsString('Resumo em linguagem simples', $html);
        $this->assertStringContainsString('href="#reembolso"', $html);
        $this->assertStringContainsString('id="reembolso"', $html);
        $this->assertStringContainsString('R$ 0,25 por número', $html);
        $this->assertStringContainsString('href="'.url('/').'#builder"', $html); // menu aponta para a home
        $this->assertStringNotContainsString('bootstrap.min.css', $html);
        $this->assertStringNotContainsString('{{', $html);
        $this->assertStringNotContainsString(':fee', $html);
    }

    public function test_terms_describe_active_fee_minimum_and_cap(): void
    {
        config(['rifa.release_fee_minimum' => 5, 'rifa.release_fee_cap_percent' => 5]);

        $this->get('/terms-of-service')
            ->assertOk()
            ->assertSee('A taxa tem valor mínimo de R$ 5,00 por rifa e nunca passa de 5% do valor total dos números.')
            ->assertSee('nada é descontado das suas vendas');
    }

    public function test_terms_omit_fee_limits_when_disabled(): void
    {
        config(['rifa.release_fee_minimum' => 0, 'rifa.release_fee_cap_percent' => 0]);

        $html = $this->get('/terms-of-service')->assertOk()->getContent();

        $this->assertStringContainsString('para liberar a rifa. Não há mensalidade', $html);
        $this->assertStringNotContainsString('R$ 0,00', $html);
        $this->assertStringNotContainsString(':limits', $html);
    }

    public function test_privacy_page_follows_lgpd_without_personal_contacts(): void
    {
        $html = $this->get('/privacy-policy')->assertOk()->getContent();

        $this->assertStringContainsString('Política de privacidade', $html);
        $this->assertStringContainsString('LGPD', $html);
        $this->assertStringNotContainsString('RGPD', $html);
        $this->assertStringNotContainsString('hotmail.com', $html);
        $this->assertStringContainsString('href="'.e(config('rifa.support_url')).'"', $html);
        $this->assertStringContainsString('href="'.url('/terms-of-service').'"', $html);
    }

    public function test_legal_pages_in_english(): void
    {
        $this->get('/terms-of-service?lang=en')->assertOk()->assertSee('Terms of service')->assertSee('Plain-language summary');
        $this->get('/privacy-policy?lang=en')->assertOk()->assertSee('Your rights')->assertSee('lang="en"', false);
    }

    public function test_finder_page_does_not_list_raffles(): void
    {
        $raffle = Raffle::factory()->create(['title' => 'Rifa secreta do churrasco']);

        $this->get('/sortitionListAll')
            ->assertOk()
            ->assertSee('Encontre a rifa do seu amigo')
            ->assertSee('name="code"', false)
            ->assertDontSee($raffle->title)
            ->assertDontSee('Página em Construção');
    }

    public function test_finder_redirects_from_code_or_full_link(): void
    {
        $raffle = Raffle::factory()->create(['share_code' => 'churrasco-do-ze']);

        $this->get('/sortitionListAll?code=churrasco-do-ze')->assertRedirect('/share/churrasco-do-ze');
        $this->get('/sortitionListAll?code='.urlencode(' https://entreamigosrifa.com.br/share/churrasco-do-ze?utm=wa '))
            ->assertRedirect('/share/'.$raffle->share_code);
    }

    public function test_finder_shows_error_and_escapes_unknown_code(): void
    {
        $html = $this->get('/sortitionListAll?code='.urlencode('"><script>alert(1)</script>'))->assertOk()->getContent();

        $this->assertStringContainsString('Não encontramos nenhuma rifa', $html);
        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }
}
