<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformAdmin;
use App\Models\Raffle;
use App\Services\Platform\PlatformCustomerList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Lista de donos da gestão: busca, chips com contagem, ordenação, máscara LGPD, dinheiro por papel e 404 para quem não é da gestão.
 */
class PlatformCustomerListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /**
     * @return array{connected: Customer, broken: Customer, plain: Customer, blocked: Customer}
     */
    private function seedOwners(): array
    {
        $connected = Customer::factory()->withMercadoPago(['access_token' => 'APP_USR-super-secret', 'refresh_token' => 'TG-refresh-secret'])->create([
            'name' => 'Maria <b>Souza</b>', 'email' => 'maria@gmail.com', 'phone' => '18991234115', 'created_at' => now()->subDays(3),
        ]);
        $broken = Customer::factory()->withMercadoPago(['access_token' => 'APP_USR-x'], ['token_error_at' => now()])
            ->create(['name' => 'Joao Erro', 'created_at' => now()->subDays(2)]);
        $plain = Customer::factory()->create(['name' => 'Pedro Sem MP', 'email' => 'pedro@example.com', 'created_at' => now()->subDay()]);
        $blocked = Customer::factory()->create(['name' => 'Ana Bloqueada', 'blocked_at' => now(), 'blocked_reason' => 'Fraude', 'created_at' => now()]);

        $active = Raffle::factory()->for($connected)->create();
        Raffle::factory()->for($connected)->awaitingPayment()->create();
        Raffle::factory()->for($broken)->awaitingPayment()->create();
        $plainRaffle = Raffle::factory()->for($plain)->create();
        Raffle::factory()->for($blocked)->awaitingPayment()->create();

        NumberPayment::factory()->for($active)->for(Customer::factory())->approved()->create(['amount' => 40]);
        NumberPayment::factory()->for($plainRaffle)->for(Customer::factory())->approved()->create(['amount' => 90]);
        NumberPayment::factory()->for($plainRaffle)->for(Customer::factory())->pending()->create(['amount' => 500]);

        // Só comprador (sem rifa): não é dono
        Customer::factory()->create(['name' => 'Colaborador Comprador']);

        return compact('connected', 'broken', 'plain', 'blocked');
    }

    public function test_chips_count_owners_and_filters_apply(): void
    {
        $owners = $this->seedOwners();
        $list = app(PlatformCustomerList::class);

        $result = $list->search([], true);
        $this->assertSame(['all' => 4, 'active' => 2, 'connected' => 1, 'error' => 1, 'none' => 2, 'blocked' => 1], $result['counts']);
        $this->assertSame(4, $result['total']);

        $this->assertSame([$owners['connected']->id], $list->search(['mp' => 'connected'], true)['items']->pluck('id')->all());
        $this->assertSame([$owners['broken']->id], $list->search(['mp' => 'error'], true)['items']->pluck('id')->all());
        $this->assertSame([$owners['blocked']->id, $owners['plain']->id], $list->search(['mp' => 'none'], true)['items']->pluck('id')->all());
        $this->assertSame([$owners['blocked']->id], $list->search(['status' => 'blocked'], true)['items']->pluck('id')->all());
        $this->assertSame([$owners['plain']->id, $owners['connected']->id], $list->search(['status' => 'active'], true)['items']->pluck('id')->all());
    }

    public function test_search_by_name_email_phone_and_id(): void
    {
        $owners = $this->seedOwners();
        $list = app(PlatformCustomerList::class);

        $this->assertSame([$owners['plain']->id], $list->search(['q' => 'pedro'], true)['items']->pluck('id')->all());
        $this->assertSame([$owners['connected']->id], $list->search(['q' => 'maria@gmail'], true)['items']->pluck('id')->all());
        $this->assertSame([$owners['connected']->id], $list->search(['q' => '(18) 99123-4115'], true)['items']->pluck('id')->all());
        $this->assertContains($owners['broken']->id, $list->search(['q' => (string) $owners['broken']->id], true)['items']->pluck('id')->all());
        $this->assertSame(0, $list->search(['q' => 'Colaborador'], true)['total']);
        $this->assertSame(1, $list->search(['q' => 'pedro'], true)['counts']['all']);
    }

    public function test_sorts_by_volume_and_by_sign_up(): void
    {
        $owners = $this->seedOwners();
        $list = app(PlatformCustomerList::class);

        $byVolume = $list->search(['sort' => 'volume'], true)['items'];
        $this->assertSame([$owners['plain']->id, $owners['connected']->id], $byVolume->take(2)->pluck('id')->all());
        $this->assertEqualsWithDelta(90.0, (float) $byVolume->first()->approved_volume, 0.001);

        $this->assertSame($owners['connected']->id, $list->search(['sort' => 'oldest'], true)['items']->first()->id);
        $this->assertSame($owners['blocked']->id, $list->search([], true)['items']->first()->id);
        $this->assertSame('recent', $list->search(['sort' => 'volume'], false)['sort']);
    }

    public function test_page_masks_contacts_and_never_shows_tokens(): void
    {
        $this->seedOwners();

        $html = $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
            ->get(route('platform.customers.index'))
            ->assertOk()
            ->assertHeader('X-Robots-Tag')
            ->getContent();

        $this->assertStringContainsString('ma***@gmail.com', $html);
        $this->assertStringContainsString('(18) 9****-4115', $html);
        $this->assertStringNotContainsString('maria@gmail.com', $html);
        $this->assertStringNotContainsString('18991234115', $html);
        $this->assertStringNotContainsString('APP_USR', $html);
        $this->assertStringNotContainsString('TG-refresh', $html);
        $this->assertStringContainsString('Maria &lt;b&gt;Souza&lt;/b&gt;', $html);
        $this->assertStringContainsString('Volume aprovado', $html);
        $this->assertStringContainsString('90,00', $html);
        $this->assertStringContainsString('noindex', $html);
    }

    public function test_support_sees_the_list_without_money(): void
    {
        $this->seedOwners();

        $html = $this->actingAs(PlatformAdmin::factory()->support()->create(), 'platform')
            ->get(route('platform.customers.index', ['sort' => 'volume']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Pedro Sem MP', $html);
        $this->assertStringNotContainsString('Volume aprovado', $html);
        $this->assertStringNotContainsString('90,00', $html);
    }

    public function test_dashboard_alert_filter_is_accepted(): void
    {
        $this->seedOwners();

        $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
            ->get(route('platform.customers.index', ['mp' => 'error']))
            ->assertOk()
            ->assertSee('Joao Erro')
            ->assertDontSee('Pedro Sem MP');
    }

    public function test_list_query_count_is_bounded(): void
    {
        $this->seedOwners();
        Customer::factory()->count(10)->create()->each(fn (Customer $owner) => Raffle::factory()->for($owner)->create());
        $admin = PlatformAdmin::factory()->create();

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->actingAs($admin, 'platform')->get(route('platform.customers.index'))->assertOk();

        $this->assertLessThanOrEqual(10, $queries);
    }

    public function test_visitor_and_raffle_owner_get_404(): void
    {
        $owner = Customer::factory()->create();

        $this->get(route('platform.customers.index'))->assertNotFound();
        $this->actingAs($owner, 'admin')->get(route('platform.customers.index'))->assertNotFound();
    }
}
