<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\PlatformAdmin;
use App\Models\Raffle;
use App\Services\Platform\PlatformRaffleList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Lista de rifas da gestão: busca (título, código, dono, id), chips com contagem, filtro do alerta do painel (?stale=),
 * sorteio vencido, coluna de dinheiro só para quem vê pagamentos e consultas limitadas.
 */
class PlatformRaffleListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /** @return array<string, Raffle> */
    private function seedRaffles(): array
    {
        $maria = Customer::factory()->create(['name' => 'Maria Souza', 'email' => 'maria@gmail.com']);
        $joao = Customer::factory()->create(['name' => 'João Lima']);

        return [
            'moto' => Raffle::factory()->for($maria)->create(['title' => 'Rifa da Moto', 'share_code' => 'moto123', 'draw_date' => now()->addDays(5)]),
            'tv' => Raffle::factory()->for($joao)->awaitingPayment()->create(['title' => 'Televisão', 'share_code' => 'tvcode', 'created_at' => now()->subDays(5)]),
            'fresh' => Raffle::factory()->for($joao)->awaitingPayment()->create(['title' => 'Bicicleta', 'share_code' => 'bikecode']),
            'overdue' => Raffle::factory()->for($joao)->create(['title' => 'Celular', 'share_code' => 'phonecode', 'draw_date' => now()->subDay()]),
            'done' => Raffle::factory()->for($maria)->create(['title' => 'Cesta', 'share_code' => 'basketcode', 'status' => Raffle::STATUS_FINISHED, 'draw_date' => now()->subDays(3)]),
            'suspended' => Raffle::factory()->for($maria)->suspended()->create(['title' => 'Notebook', 'share_code' => 'laptopcode']),
        ];
    }

    /** @param  array<string, mixed>  $query */
    private function titles(array $query): array
    {
        return app(PlatformRaffleList::class)->search($query)['items']->pluck('title')->sort()->values()->all();
    }

    public function test_chip_counts_and_filters(): void
    {
        $this->seedRaffles();
        $result = app(PlatformRaffleList::class)->search([]);

        $this->assertSame(['all' => 6, 'awaiting' => 2, 'active' => 3, 'finished' => 1, 'suspended' => 1, 'overdue' => 1], $result['counts']);
        $this->assertSame(['Bicicleta', 'Televisão'], $this->titles(['status' => 'awaiting']));
        $this->assertSame(['Notebook'], $this->titles(['status' => 'suspended']));
        $this->assertSame(['Celular'], $this->titles(['status' => 'overdue']));
        $this->assertSame(['Cesta'], $this->titles(['status' => 'finished']));
        $this->assertSame(6, app(PlatformRaffleList::class)->search(['status' => 'invalid'])['total']);
    }

    public function test_stale_filter_matches_the_dashboard_alert(): void
    {
        $this->seedRaffles();

        $this->assertSame(['Televisão'], $this->titles(['status' => 'awaiting', 'stale' => 3]));
        $this->assertSame(0, app(PlatformRaffleList::class)->search(['status' => 'active', 'stale' => 3])['stale']);
    }

    public function test_search_by_title_code_owner_and_id(): void
    {
        $raffles = $this->seedRaffles();

        $this->assertSame(['Rifa da Moto'], $this->titles(['q' => 'moto']));
        $this->assertSame(['Rifa da Moto'], $this->titles(['q' => 'moto123']));
        $this->assertSame(['Cesta', 'Notebook', 'Rifa da Moto'], $this->titles(['q' => 'maria@gmail']));
        $this->assertSame(['Celular'], $this->titles(['q' => (string) $raffles['overdue']->id]));
        $this->assertSame(1, app(PlatformRaffleList::class)->search(['q' => 'Maria', 'status' => 'suspended'])['total']);
    }

    public function test_page_lists_raffles_with_owner_bar_and_badges(): void
    {
        $raffles = $this->seedRaffles();
        $raffles['moto']->takenNumbers()->create(['number' => 1, 'situation' => Raffle::UNAVAILABLE, 'customer_id' => $raffles['moto']->customer_id]);

        $html = $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
            ->get(route('platform.raffles.index'))
            ->assertOk()
            ->assertHeader('X-Robots-Tag')
            ->getContent();

        $this->assertStringContainsString('Rifa da Moto', $html);
        $this->assertStringContainsString('Maria Souza', $html);
        $this->assertStringContainsString('adm-stackbar', $html);
        $this->assertStringContainsString('Suspensa', $html);
        $this->assertStringContainsString('Arrecadado', $html);
        $this->assertStringContainsString(route('platform.raffles.show', $raffles['moto']->id), $html);
    }

    public function test_support_does_not_see_collected_money(): void
    {
        $this->seedRaffles();

        $html = $this->actingAs(PlatformAdmin::factory()->support()->create(), 'platform')
            ->get(route('platform.raffles.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Rifa da Moto', $html);
        $this->assertStringNotContainsString('Arrecadado', $html);
    }

    public function test_dashboard_alert_links_to_the_filtered_list(): void
    {
        $this->seedRaffles();

        $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
            ->get(route('platform.dashboard'))
            ->assertOk()
            ->assertSee(e(route('platform.raffles.index', ['status' => 'awaiting', 'stale' => 3])), false);

        $this->get(route('platform.raffles.index', ['status' => 'awaiting', 'stale' => 3]))
            ->assertOk()
            ->assertSee('Televisão')
            ->assertDontSee('Bicicleta');
    }

    public function test_guests_and_raffle_owners_get_404(): void
    {
        $this->get(route('platform.raffles.index'))->assertNotFound();

        $this->actingAs(Customer::factory()->create(), 'admin')
            ->get(route('platform.raffles.index'))
            ->assertNotFound();
    }

    public function test_page_runs_a_bounded_number_of_queries(): void
    {
        $owner = Customer::factory()->create();
        Raffle::factory()->count(25)->for($owner)->create();
        $admin = PlatformAdmin::factory()->create();

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->actingAs($admin, 'platform')->get(route('platform.raffles.index'))->assertOk();

        $this->assertLessThanOrEqual(12, $queries);
    }
}
