<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use App\Models\Raffle;
use App\Services\LoteriaFederal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ganhadores e encerramento (/admin/sortition/{id}/winnerLottery): prévia, adicionar/remover ganhador, encerrar.
 */
class WinnersTest extends TestCase
{
    use RefreshDatabase;

    private Customer $owner;

    private Customer $ana;

    private Raffle $raffle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Http::fake(['servicebus2.caixa.gov.br/*' => Http::response([
            'numero' => 5900,
            'dataApuracao' => '18/11/2026',
            'numeroConcursoProximo' => 5901,
            'listaDezenas' => ['012345', '067800', '099999'],
            'listaMunicipioUFGanhadores' => [['posicao' => 1], ['posicao' => 2], ['posicao' => 3]],
            'listaRateioPremio' => [['valorPremio' => 500000], ['valorPremio' => 27000], ['valorPremio' => 24000]],
        ]), '*' => Http::response([], 200)]);

        $this->owner = Customer::factory()->create();
        $this->ana = Customer::factory()->create(['name' => 'Ana Souza', 'phone' => '18999990001', 'email' => 'ana@example.com']);

        $this->raffle = Raffle::factory()
            ->withNumbers([45], Raffle::UNAVAILABLE, $this->ana->id)
            ->withNumbers([7], Raffle::RESERVED, $this->ana->id)
            ->create(['customer_id' => $this->owner->id, 'title' => 'Moto Honda', 'share_code' => 'moto']);
    }

    private function url(string $path = '/winnerLottery'): string
    {
        return '/admin/sortition/'.$this->raffle->id.$path;
    }

    public function test_page_shows_single_form_with_lottery_shortcut(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->get($this->url())
            ->assertOk()
            ->assertSee('Registrar ganhador')
            ->assertSee('1º prêmio')                 // próximo prêmio a registrar
            ->assertSee('name="number"', false)
            ->assertSee('name="prize"', false)       // prêmio visível desde o início
            ->assertSee('Usar resultado da Loteria Federal')
            ->assertSee('012345')
            ->assertSee('@click="pick(45)"', false)  // 100 números: 2 últimos dígitos
            ->assertSee('@click="pick(100)"', false) // "00" = 100
            ->assertSee('Nenhum ganhador ainda')
            ->assertSee('Registre pelo menos um ganhador para encerrar.')
            ->assertDontSee('jquery.min.js', false);
    }

    public function test_lottery_shortcut_hides_results_outside_the_raffle(): void
    {
        $this->raffle->update(['total_numbers' => 500]); // 012345 → 345 cabe; 067800 e 099999 não

        $this->actingAs($this->owner, 'admin')
            ->get($this->url())
            ->assertOk()
            ->assertSee('@click="pick(345)"', false)
            ->assertDontSee('067800')
            ->assertDontSee('099999')
            ->assertDontSee('Fora da faixa');
    }

    public function test_suggested_number_uses_last_digits(): void
    {
        $this->assertSame(45, LoteriaFederal::suggestedNumber('012345', 100));
        $this->assertSame(100, LoteriaFederal::suggestedNumber('067800', 100));
        $this->assertSame(345, LoteriaFederal::suggestedNumber('012345', 500));
        $this->assertNull(LoteriaFederal::suggestedNumber('012999', 500));
        $this->assertSame(1000, LoteriaFederal::suggestedNumber('091000', 1000));
    }

    public function test_preview_shows_buyer_without_saving(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->getJson($this->url('/winnerPreview?number=45'))
            ->assertOk()
            ->assertJson(['state' => 'buyer', 'name' => 'Ana Souza', 'phone' => '(18) 99999-0001', 'status' => 'paid', 'label' => '045']);

        $this->actingAs($this->owner, 'admin')
            ->getJson($this->url('/winnerPreview?number=7'))
            ->assertOk()
            ->assertJson(['state' => 'buyer', 'status' => 'pending']);

        $this->actingAs($this->owner, 'admin')->getJson($this->url('/winnerPreview?number=50'))->assertOk()->assertJson(['state' => 'none']);
        $this->actingAs($this->owner, 'admin')->getJson($this->url('/winnerPreview?number=101'))->assertStatus(422)->assertJson(['state' => 'exceeded']);
        $this->actingAs($this->owner, 'admin')->getJson($this->url('/winnerPreview?number=0'))->assertStatus(422)->assertJson(['state' => 'invalid']);

        $this->assertSame([], $this->raffle->fresh()->winnersList());
    }

    public function test_add_winner_registers_buyer_and_celebrates(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->post($this->url(), ['number' => 45])
            ->assertRedirect($this->url().'?status=created_winner');

        $winners = $this->raffle->fresh()->winnersList();
        $this->assertCount(1, $winners);
        $this->assertSame('Ana Souza', $winners[0]->name);

        $html = $this->actingAs($this->owner, 'admin')->get($this->url().'?status=created_winner')->assertOk()->getContent();
        $this->assertStringContainsString('"celebrate":true', $html);
        $this->assertStringContainsString('adm-winner is-new', $html);
        $this->assertStringContainsString('Ana Souza', $html);
        $this->assertStringContainsString('https://wa.me/5518999990001', $html);

        // Duplicado: prévia e envio recusam
        $this->actingAs($this->owner, 'admin')->getJson($this->url('/winnerPreview?number=45'))->assertStatus(422)->assertJson(['state' => 'duplicate']);
        $this->actingAs($this->owner, 'admin')->post($this->url(), ['number' => 45])->assertRedirect($this->url().'?status=duplicate_register_winner');
        $this->assertCount(1, $this->raffle->fresh()->winnersList());
    }

    public function test_multiple_winners_with_prizes_show_in_admin_and_public_page(): void
    {
        $this->actingAs($this->owner, 'admin')->post($this->url(), ['number' => 45, 'prize' => 'Moto']);
        $this->actingAs($this->owner, 'admin')->post($this->url(), ['number' => 50, 'prize' => '  Capacete {{title}}  ']);
        $this->actingAs($this->owner, 'admin')->post($this->url(), ['number' => 60]);

        $list = $this->raffle->fresh()->winnersList();
        $this->assertSame([45, 50, 60], array_map(fn ($w) => (int) $w->number, $list));
        $winners = collect($list)->keyBy('number');
        $this->assertSame('Moto', $winners[45]->prize);
        $this->assertSame('Capacete {{title}}', $winners[50]->prize);
        $this->assertSame('', $winners[60]->prize);

        $this->actingAs($this->owner, 'admin')
            ->get($this->url())
            ->assertOk()
            ->assertSee('name="prize"', false)
            ->assertSeeInOrder(['1º prêmio · Moto', '2º prêmio · Capacete {&#123;title}}', '3º prêmio'], false)
            ->assertSee('4º prêmio'); // próximo a registrar

        $this->actingAs($this->owner, 'admin')->post($this->url('/executeFinishLottery'));

        $this->get('/share/moto')
            ->assertOk()
            ->assertSee('Ana Souza')
            ->assertSeeInOrder(['Moto', 'Capacete {&#123;title}}'], false);
    }

    public function test_add_number_without_buyer(): void
    {
        $this->actingAs($this->owner, 'admin')->post($this->url(), ['number' => 50])->assertRedirect();

        $this->actingAs($this->owner, 'admin')
            ->get($this->url())
            ->assertSee('Número sem ganhador')
            ->assertSee('Sem comprador');
    }

    public function test_remove_winner_requires_post(): void
    {
        $this->actingAs($this->owner, 'admin')->post($this->url(), ['number' => 45]);
        $this->actingAs($this->owner, 'admin')->post($this->url(), ['number' => 50]);

        $this->actingAs($this->owner, 'admin')->get($this->url('/deleteWinnerLottery/0'))->assertStatus(405);

        $this->actingAs($this->owner, 'admin')
            ->post($this->url('/deleteWinnerLottery/1'))
            ->assertRedirect($this->url().'?status=deleted_winner');

        $winners = $this->raffle->fresh()->winnersList();
        $this->assertCount(1, $winners);
        $this->assertSame(45, (int) $winners[0]->number);
    }

    public function test_finish_requires_winner_and_releases_orphan_numbers(): void
    {
        // preso sem comprador (cliente excluído)
        $this->raffle->takenNumbers()->create(['number' => 90, 'situation' => Raffle::RESERVED, 'customer_id' => null]);

        $this->actingAs($this->owner, 'admin')
            ->post($this->url('/executeFinishLottery'))
            ->assertRedirect($this->url().'?status=winner_not_exists');
        $this->assertSame(Raffle::STATUS_ACTIVE, $this->raffle->fresh()->status);

        $this->actingAs($this->owner, 'admin')->post($this->url(), ['number' => 45]);
        $this->actingAs($this->owner, 'admin')
            ->post($this->url('/executeFinishLottery'))
            ->assertRedirect('/admin/sortition?status=update_finish_sortition');

        $raffle = $this->raffle->fresh();
        $this->assertSame(Raffle::STATUS_FINISHED, $raffle->status);
        $this->assertFalse($raffle->takenNumbers()->where('number', 90)->exists());

        $this->actingAs($this->owner, 'admin')
            ->get($this->url())
            ->assertSee('Rifa encerrada: os ganhadores aparecem na página pública.');
    }

    public function test_other_owner_cannot_touch_winners(): void
    {
        $intruder = Customer::factory()->create();

        $this->actingAs($intruder, 'admin')->getJson($this->url('/winnerPreview?number=45'))->assertNotFound();
        $this->actingAs($intruder, 'admin')->post($this->url(), ['number' => 45])->assertRedirect('/admin/sortition');
        $this->actingAs($intruder, 'admin')->post($this->url('/executeFinishLottery'))->assertRedirect('/admin/sortition');

        $this->assertSame([], $this->raffle->fresh()->winnersList());
        $this->assertSame(Raffle::STATUS_ACTIVE, $this->raffle->fresh()->status);
    }

    public function test_page_is_translated_to_english(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->withHeader('Accept-Language', 'en')
            ->get($this->url().'?lang=en')
            ->assertOk()
            ->assertSee('Register a winner')
            ->assertSee('Federal Lottery result')
            ->assertSee('No winners yet');
    }

    public function test_public_page_of_finished_raffle_lists_winners_by_prize(): void
    {
        $this->raffle->update([
            'status' => Raffle::STATUS_FINISHED,
            'winners' => json_encode([
                ['number' => 45, 'name' => 'Ana Souza', 'email' => 'ana@example.com', 'prize' => 'Moto'],
                ['number' => 7, 'name' => 'Ana Souza', 'phone' => '18999990001', 'prize' => 'Capacete'],
            ]),
        ]);

        $this->get('/share/moto')
            ->assertOk()
            ->assertSee('Resultado do sorteio')
            ->assertSee('Moto Honda')
            ->assertSeeInOrder(['1º prêmio', 'Moto', '45', '2º prêmio', 'Capacete', '07'])
            ->assertSee('rf-winner--first', false);
    }
}
