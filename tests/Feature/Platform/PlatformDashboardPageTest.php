<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\PlatformAdmin;
use App\Models\Raffle;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tela do painel da gestão por papel: dinheiro só para quem pode, dados pessoais mascarados, período e limite de consultas.
 */
class PlatformDashboardPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function seedPlatform(): void
    {
        $owner = Customer::factory()->withMercadoPago(['access_token' => 'APP_USR-super-secret-token', 'refresh_token' => 'TG-refresh-secret'])->create([
            'name' => 'Maria <b>Souza</b>',
            'email' => 'maria@gmail.com',
            'phone' => '18991234115',
        ]);
        $broken = Customer::factory()->withMercadoPago([], ['external_account_id' => '1', 'token_error_at' => now()])->create();
        Raffle::factory()->for($broken)->awaitingPayment()->create(['created_at' => now()->subDays(5)]);

        $raffles = Raffle::factory()->count(3)->for($owner)->create();
        foreach ($raffles as $raffle) {
            Transaction::factory()->for($raffle)->amount(12.5)->create(['created_at' => now()->subDays(2)]);
            NumberPayment::factory()->for($raffle)->for(Customer::factory())->approved()->create(['amount' => 40]);
        }
        NumberPayment::factory()->for($raffles[0])->for(Customer::factory())->approved()->withIssue()->create();
    }

    public function test_owner_sees_money_alerts_and_masked_owner_data(): void
    {
        $this->seedPlatform();

        $html = $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
            ->get(route('platform.dashboard'))
            ->assertOk()
            ->assertHeader('X-Robots-Tag')
            ->getContent();

        $this->assertStringContainsString('Receita de tarifas', $html);
        $this->assertStringContainsString('37,50', $html);
        $this->assertStringContainsString('Volume dos donos', $html);
        $this->assertStringContainsString('140,00', $html);
        $this->assertStringContainsString('Receita diária de tarifas', $html);
        $this->assertStringContainsString('class="adm-bars"', $html);
        $this->assertStringContainsString('1 pagamento de números com ocorrência aberta', $html);
        $this->assertStringContainsString('1 dono com erro na conexão do Mercado Pago', $html);
        $this->assertStringContainsString('1 rifa aguardando a tarifa há mais de 3 dias', $html);
        $this->assertStringContainsString('Últimas rifas liberadas', $html);
        $this->assertStringContainsString('ma***@gmail.com', $html);
        $this->assertStringContainsString('Maria &lt;b&gt;Souza&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('maria@gmail.com', $html);
        $this->assertStringNotContainsString('18991234115', $html);
        $this->assertStringNotContainsString('<b>Souza</b>', $html);
        $this->assertStringNotContainsString('super-secret', $html);
        $this->assertStringNotContainsString('refresh-secret', $html);
    }

    public function test_finance_sees_revenue_and_payment_alerts(): void
    {
        $this->seedPlatform();

        $html = $this->actingAs(PlatformAdmin::factory()->finance()->create(), 'platform')
            ->get(route('platform.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('Receita de tarifas', $html);
        $this->assertStringContainsString('Volume dos donos', $html);
        $this->assertStringContainsString('ocorrência aberta', $html);
    }

    public function test_support_does_not_see_money_or_payment_alerts(): void
    {
        $this->seedPlatform();

        $html = $this->actingAs(PlatformAdmin::factory()->support()->create(), 'platform')
            ->get(route('platform.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('Rifas criadas', $html);
        $this->assertStringContainsString('Novos donos', $html);
        $this->assertStringContainsString('1 dono com erro na conexão do Mercado Pago', $html);
        $this->assertStringContainsString('Últimas rifas liberadas', $html);
        $this->assertStringNotContainsString('Receita de tarifas', $html);
        $this->assertStringNotContainsString('Receita diária', $html);
        $this->assertStringNotContainsString('Volume dos donos', $html);
        $this->assertStringNotContainsString('ocorrência aberta', $html);
        $this->assertStringNotContainsString('12,50', $html);
        $this->assertStringNotContainsString('37,50', $html);
    }

    public function test_period_filter_marks_the_selected_chip_and_falls_back_to_30_days(): void
    {
        $admin = PlatformAdmin::factory()->create();

        $html = $this->actingAs($admin, 'platform')->get(route('platform.dashboard', ['period' => 7]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/class="adm-chip adm-chip--plain is-active" aria-current="page" href="[^"]*period=7"/', $html);
        $this->assertStringContainsString('--bars: 7', $html);

        $html = $this->actingAs($admin, 'platform')->get(route('platform.dashboard', ['period' => 'abc']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/is-active" aria-current="page" href="[^"]*period=30"/', $html);
        $this->assertStringContainsString('Tudo em ordem.', $html);
    }

    public function test_dashboard_is_english_when_requested(): void
    {
        $html = $this->actingAs(PlatformAdmin::factory()->create(), 'platform')
            ->get(route('platform.dashboard', ['lang' => 'en']))->assertOk()->getContent();

        $this->assertStringContainsString('Fee revenue', $html);
        $this->assertStringContainsString('Latest owners', $html);
    }

    public function test_dashboard_runs_at_most_15_queries(): void
    {
        $this->seedPlatform();
        $admin = PlatformAdmin::factory()->create();

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->actingAs($admin, 'platform')->get(route('platform.dashboard', ['period' => 90]))->assertOk();

        $this->assertLessThanOrEqual(15, $queries);
    }

    public function test_guest_and_raffle_owner_get_404(): void
    {
        $this->get(route('platform.dashboard'))->assertNotFound();
        $this->actingAs(Customer::factory()->create(), 'admin')->get(route('platform.dashboard'))->assertNotFound();
    }
}
