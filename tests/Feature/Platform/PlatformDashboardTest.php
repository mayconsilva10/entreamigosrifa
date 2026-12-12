<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Platform\PlatformDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Serviço do painel da gestão: somas e contagens por período (atual × anterior), volume por moeda e alertas.
 * "Agora" = 29/11/2026 12:00; período de 7 dias = 23/11 00:00 até agora; anterior = 16/11 a 22/11.
 */
class PlatformDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-11-29 12:00:00');
        $this->travelTo($this->now);
    }

    private function at(string $date): Carbon
    {
        return Carbon::parse($date);
    }

    /** @return array{buyer: Customer, r1: Raffle, r2: Raffle, r3: Raffle, r4: Raffle} */
    private function seedPlatform(): array
    {
        $ownerA = Customer::factory()->withMercadoPago(['access_token' => 'APP_USR-secret'])->create(['email' => 'maria@gmail.com', 'created_at' => $this->at('2026-11-25 09:00')]);
        $ownerB = Customer::factory()->withMercadoPago([], ['external_account_id' => '1', 'token_error_at' => $this->at('2026-11-26')])->create(['created_at' => $this->at('2026-11-20 09:00')]);
        $ownerC = Customer::factory()->create(['created_at' => $this->at('2026-11-01 09:00')]);
        $buyer = Customer::factory()->create(['created_at' => $this->at('2026-11-27 09:00')]);

        $r1 = Raffle::factory()->for($ownerA)->create(['currency' => 'BRL', 'created_at' => $this->at('2026-11-24 08:00')]);
        $r2 = Raffle::factory()->for($ownerA)->create([
            'currency' => 'USD', 'status' => Raffle::STATUS_FINISHED,
            'created_at' => $this->at('2026-11-18 08:00'), 'updated_at' => $this->at('2026-11-26 08:00'),
        ]);
        $r3 = Raffle::factory()->for($ownerB)->awaitingPayment()->create(['created_at' => $this->at('2026-11-20 08:00')]);
        $r4 = Raffle::factory()->for($ownerC)->awaitingPayment()->create(['created_at' => $this->at('2026-11-28 08:00')]);

        Transaction::factory()->for($r1)->amount(30)->create(['created_at' => $this->at('2026-11-24 10:00')]);
        Transaction::factory()->for($r1)->amount(5)->create(['created_at' => $this->at('2026-11-24 15:00')]);
        Transaction::factory()->for($r2)->amount(20)->create(['created_at' => $this->at('2026-11-18 10:00')]);
        Transaction::factory()->for($r4)->amount(99)->pending()->create(['created_at' => $this->at('2026-11-28 10:00')]);
        Transaction::factory()->for($r2)->amount(50)->create(['created_at' => $this->at('2026-11-10 10:00')]);

        $payment = fn (Raffle $raffle) => NumberPayment::factory()->for($raffle)->for($buyer);
        $payment($r1)->approved()->create(['amount' => 100, 'paid_at' => $this->at('2026-11-25 10:00')]);
        $payment($r2)->approved()->create(['amount' => 40, 'paid_at' => $this->at('2026-11-26 10:00')]);
        $payment($r1)->approved()->create(['amount' => 60, 'paid_at' => $this->at('2026-11-17 10:00')]);
        $payment($r1)->pending()->create(['amount' => 70]);
        $payment($r1)->refunded()->create(['amount' => 80, 'paid_at' => $this->at('2026-11-25 10:00')]);
        $payment($r1)->approved()->withIssue()->create(['amount' => 10, 'paid_at' => $this->at('2026-11-25 11:00'), 'issue_resolved_at' => $this->at('2026-11-26')]);
        $payment($r1)->pending()->create(['method' => NumberPayment::METHOD_CHECKOUT_PRO, 'gateway_status' => 'in_process', 'created_at' => $this->at('2026-11-19 10:00')]);
        $payment($r1)->pending()->create(['method' => NumberPayment::METHOD_CHECKOUT_PRO, 'gateway_status' => 'in_process', 'created_at' => $this->at('2026-11-27 10:00')]);

        return compact('buyer', 'r1', 'r2', 'r3', 'r4');
    }

    public function test_period_accepts_only_known_values(): void
    {
        $this->assertSame(7, PlatformDashboard::period('7'));
        $this->assertSame(90, PlatformDashboard::period(90));
        $this->assertSame(30, PlatformDashboard::period('15'));
        $this->assertSame(30, PlatformDashboard::period(null));
        $this->assertSame(30, PlatformDashboard::period('7 OR 1=1'));
    }

    public function test_change_is_null_without_a_previous_base(): void
    {
        $this->assertSame(75, PlatformDashboard::change(35, 20));
        $this->assertSame(-50, PlatformDashboard::change(10, 20));
        $this->assertSame(0, PlatformDashboard::change(5, 5));
        $this->assertNull(PlatformDashboard::change(5, 0));
    }

    public function test_revenue_sums_approved_fees_by_period_and_by_day(): void
    {
        $this->seedPlatform();

        $summary = app(PlatformDashboard::class)->summary(7);

        $this->assertSame(7, $summary['period']);
        $this->assertSame('2026-11-23 00:00:00', $summary['start']->toDateTimeString());
        $this->assertSame(35.0, $summary['revenue']['current']);
        $this->assertSame(20.0, $summary['revenue']['previous']);
        $this->assertSame(75, $summary['revenue']['change']);
        $this->assertSame('BRL', $summary['revenue']['currency']);

        $daily = $summary['revenue']['daily'];
        $this->assertCount(7, $daily);
        $this->assertSame('2026-11-23', $daily[0]['date']->toDateString());
        $this->assertSame('2026-11-29', $daily[6]['date']->toDateString());
        $this->assertSame(35.0, $daily[1]['amount']);
        $this->assertSame(35.0, array_sum(array_column($daily, 'amount')));
    }

    public function test_owner_volume_is_split_by_currency_and_ignores_unapproved_payments(): void
    {
        $this->seedPlatform();

        $volume = app(PlatformDashboard::class)->summary(7)['volume'];

        $this->assertSame(['BRL' => 110.0, 'USD' => 40.0], $volume['current']);
        $this->assertSame(['BRL' => 60.0], $volume['previous']);
    }

    public function test_raffle_and_owner_counts_compare_with_the_previous_period(): void
    {
        $this->seedPlatform();

        $summary = app(PlatformDashboard::class)->summary(7);

        $this->assertSame(['current' => 2, 'previous' => 2, 'change' => 0], $summary['raffles']['created']);
        $this->assertSame(['current' => 1, 'previous' => 1, 'change' => 0], $summary['raffles']['released']);
        $this->assertSame(['current' => 1, 'previous' => 0, 'change' => null], $summary['raffles']['finished']);
        $this->assertSame(1, $summary['raffles']['stale_awaiting']);

        $this->assertSame(3, $summary['owners']['total'], 'Comprador sem rifa não é dono.');
        $this->assertSame(1, $summary['owners']['connected']);
        $this->assertSame(33, $summary['owners']['connected_percent']);
        $this->assertSame(['current' => 1, 'previous' => 1, 'change' => 0], $summary['owners']['new']);
    }

    public function test_alerts_count_open_issues_token_errors_stale_reviews_and_awaiting_raffles(): void
    {
        $this->seedPlatform();

        $alerts = app(PlatformDashboard::class)->summary(7)['alerts'];

        $this->assertSame([
            'payment_issues' => 1,
            'token_errors' => 1,
            'stale_reviews' => 1,
            'stale_awaiting' => 1,
        ], $alerts);
    }

    public function test_longer_period_includes_older_data(): void
    {
        $this->seedPlatform();

        $summary = app(PlatformDashboard::class)->summary(30);

        $this->assertSame(105.0, $summary['revenue']['current']);
        $this->assertSame(0.0, $summary['revenue']['previous']);
        $this->assertNull($summary['revenue']['change']);
        $this->assertCount(30, $summary['revenue']['daily']);
        $this->assertSame(['BRL' => 170.0, 'USD' => 40.0], $summary['volume']['current']);
    }

    public function test_latest_lists_are_ordered_and_never_load_the_mercado_pago_token(): void
    {
        ['r1' => $r1] = $this->seedPlatform();

        $summary = app(PlatformDashboard::class)->summary(7);

        $releases = $summary['latest_releases'];
        $this->assertCount(4, $releases);
        $this->assertSame($r1->id, $releases[0]['raffle']->id);
        $this->assertSame(5.0, $releases[0]['amount']);
        $this->assertSame($r1->customer_id, $releases[0]['owner']->id);

        $owners = $summary['latest_owners'];
        $this->assertSame(['maria@gmail.com', null, null], $owners->pluck('email')->all());
        $this->assertSame(2, $owners[0]->raffles_count);
        $this->assertSame(1, (int) $owners[0]->mp_connected);
        $this->assertFalse($owners[0]->relationLoaded('mercadoPagoAccount'));
        $this->assertStringNotContainsString('APP_USR-secret', json_encode($owners[0]->getAttributes()));
    }

    public function test_empty_platform_returns_zeros(): void
    {
        $summary = app(PlatformDashboard::class)->summary(30);

        $this->assertSame(0.0, $summary['revenue']['current']);
        $this->assertSame([], $summary['volume']['current']);
        $this->assertSame(0, $summary['owners']['connected_percent']);
        $this->assertSame([], $summary['latest_releases']);
        $this->assertCount(0, $summary['latest_owners']);
    }
}
