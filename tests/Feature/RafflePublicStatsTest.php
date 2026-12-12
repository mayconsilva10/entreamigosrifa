<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use App\Services\RaffleNumbers;
use App\Services\RafflePublicStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Tests\TestCase;

class RafflePublicStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_participants_count_only_distinct_buyers_with_paid_numbers(): void
    {
        [$ana, $bia, $caio] = Customer::factory()->count(3)->create();
        $raffle = Raffle::factory()
            ->withNumbers([1, 2], Raffle::UNAVAILABLE, $ana->id)
            ->withNumbers([3], Raffle::UNAVAILABLE, $bia->id)
            ->withNumbers([4], Raffle::RESERVED, $caio->id)
            ->create(['total_numbers' => 10]);

        $this->assertSame(2, app(RafflePublicStats::class)->participants($raffle));
    }

    public function test_purchases_last_hour_count_each_confirmation_once(): void
    {
        Date::setTestNow('2026-11-30 12:00:00');
        [$ana, $bia, $caio] = Customer::factory()->count(3)->create();
        $raffle = Raffle::factory()
            ->withNumbers([1, 2, 3], Raffle::RESERVED, $ana->id)
            ->withNumbers([4], Raffle::RESERVED, $bia->id)
            ->withNumbers([5], Raffle::UNAVAILABLE, $caio->id)
            ->create(['total_numbers' => 10]);
        RaffleNumber::query()->where('number', 5)->update(['paid_at' => now()->subHours(2)]);

        $numbers = app(RaffleNumbers::class);
        $numbers->confirm($raffle, [$ana->id]);
        $numbers->confirmNumbers($raffle, $bia->id, [4, 6]);

        $this->assertSame(2, app(RafflePublicStats::class)->purchasesLastHour($raffle));
        $this->assertSame(3, app(RafflePublicStats::class)->participants($raffle));
    }

    public function test_ranking_orders_by_paid_numbers_and_breaks_ties_by_first_purchase(): void
    {
        $ana = Customer::factory()->create(['name' => 'Ana Maria Souza', 'phone' => '18911112222', 'email' => 'ana@example.com']);
        $bia = Customer::factory()->create(['name' => 'Bia Lima']);
        $caio = Customer::factory()->create(['name' => 'Caio']);
        $duda = Customer::factory()->create(['name' => 'Duda Reis']);
        $raffle = Raffle::factory()
            ->withNumbers([1, 2, 3], Raffle::UNAVAILABLE, $ana->id)
            ->withNumbers([4, 5], Raffle::UNAVAILABLE, $bia->id)
            ->withNumbers([6, 7], Raffle::UNAVAILABLE, $caio->id)
            ->withNumbers([8], Raffle::UNAVAILABLE, $duda->id)
            ->withNumbers([9, 10, 11, 12], Raffle::RESERVED, $duda->id)
            ->create(['total_numbers' => 20]);
        RaffleNumber::query()->whereIn('number', [6, 7])->update(['paid_at' => now()->subDay()]);

        $ranking = app(RafflePublicStats::class)->ranking($raffle);

        $this->assertSame([
            ['name' => 'Ana Maria', 'numbers' => 3],
            ['name' => 'Caio', 'numbers' => 2],
            ['name' => 'Bia Lima', 'numbers' => 2],
        ], $ranking);
    }

    public function test_page_shows_participants_and_ranking_without_sensitive_data(): void
    {
        $ana = Customer::factory()->create(['name' => 'Ana Maria Souza', 'phone' => '18911112222', 'email' => 'ana@example.com']);
        $raffle = Raffle::factory()
            ->withNumbers([1, 2], Raffle::UNAVAILABLE, $ana->id)
            ->create(['total_numbers' => 10, 'show_participants' => true, 'show_ranking' => true]);

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();

        $this->assertStringContainsString('class="rf-pstats"', $html);
        $this->assertStringContainsString('1 participante', $html);
        $this->assertStringContainsString('1 compra na última hora', $html);
        $this->assertStringContainsString('Top 3 colaboradores', $html);
        $this->assertStringContainsString('<span class="rf-ranking__name">Ana Maria</span>', $html);
        $this->assertStringContainsString('2 números', $html);
        $this->assertStringNotContainsString('Souza', $html);
        $this->assertStringNotContainsString('18911112222', $html);
        $this->assertStringNotContainsString('ana@example.com', $html);
        $this->assertStringNotContainsString('{{', $html);
    }

    public function test_mobile_layout_shows_the_stats_in_english(): void
    {
        $ana = Customer::factory()->create(['name' => 'Ana Souza']);
        $raffle = Raffle::factory()
            ->withNumbers([1, 2, 3], Raffle::UNAVAILABLE, $ana->id)
            ->create(['total_numbers' => 10, 'show_participants' => true, 'show_ranking' => true]);
        $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

        $html = $this->withHeader('User-Agent', $iphone)->get("/share/{$raffle->share_code}?lang=en")->assertOk()->getContent();

        $this->assertStringContainsString('<body class="rf-mobile">', $html);
        $this->assertStringContainsString('1 participant', $html);
        $this->assertStringContainsString('Top 3 buyers', $html);
        $this->assertStringContainsString('3 tickets', $html);
    }

    public function test_blocks_are_absent_when_options_are_off(): void
    {
        $ana = Customer::factory()->create(['name' => 'Ana Souza']);
        $raffle = Raffle::factory()
            ->withNumbers([1], Raffle::UNAVAILABLE, $ana->id)
            ->create(['total_numbers' => 10]);

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();

        $this->assertStringNotContainsString('rf-pstats', $html);
        $this->assertStringNotContainsString('rf-ranking', $html);
    }

    public function test_only_enabled_block_is_shown(): void
    {
        $ana = Customer::factory()->create(['name' => 'Ana Souza']);
        $raffle = Raffle::factory()
            ->withNumbers([1], Raffle::UNAVAILABLE, $ana->id)
            ->create(['total_numbers' => 10, 'show_ranking' => true]);

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();

        $this->assertStringContainsString('rf-ranking', $html);
        $this->assertStringNotContainsString('rf-pstats__facts', $html);
    }

    public function test_stats_are_hidden_while_there_are_no_sales(): void
    {
        $ana = Customer::factory()->create();
        $raffle = Raffle::factory()
            ->withNumbers([1, 2], Raffle::RESERVED, $ana->id)
            ->create(['total_numbers' => 10, 'show_participants' => true, 'show_ranking' => true]);

        $html = $this->get("/share/{$raffle->share_code}")->assertOk()->getContent();

        $this->assertStringNotContainsString('rf-pstats', $html);
    }

    public function test_recent_purchases_use_first_name_and_group_each_confirmation(): void
    {
        Date::setTestNow('2026-12-12 12:00:00');
        $ana = Customer::factory()->create(['name' => 'Ana Maria Souza', 'phone' => '18911112222', 'email' => 'ana@example.com']);
        $bia = Customer::factory()->create(['name' => 'Bia Lima']);
        $caio = Customer::factory()->create(['name' => 'Caio']);
        $raffle = Raffle::factory()
            ->withNumbers([7, 3, 5], Raffle::UNAVAILABLE, $ana->id)
            ->withNumbers([9], Raffle::UNAVAILABLE, $bia->id)
            ->withNumbers([12], Raffle::RESERVED, $caio->id)
            ->create(['total_numbers' => 20]);
        RaffleNumber::query()->whereIn('number', [3, 5, 7])->update(['paid_at' => now()->subMinutes(30)]);
        RaffleNumber::query()->where('number', 9)->update(['paid_at' => now()->subMinutes(5)]);

        $purchases = app(RafflePublicStats::class)->recentPurchases($raffle);

        $this->assertSame([
            ['name' => 'Bia', 'number' => 9, 'count' => 1, 'paidAt' => now()->subMinutes(5)->toIso8601String()],
            ['name' => 'Ana', 'number' => 3, 'count' => 3, 'paidAt' => now()->subMinutes(30)->toIso8601String()],
        ], $purchases);
    }

    public function test_recent_purchases_are_limited(): void
    {
        $buyers = Customer::factory()->count(RafflePublicStats::RECENT_PURCHASES_SIZE + 2)->create();
        $factory = Raffle::factory();
        foreach ($buyers as $index => $buyer) {
            $factory = $factory->withNumbers([$index + 1], Raffle::UNAVAILABLE, $buyer->id);
        }
        $raffle = $factory->create(['total_numbers' => 50]);
        foreach ($buyers as $index => $buyer) {
            RaffleNumber::query()->where('number', $index + 1)->update(['paid_at' => now()->subMinutes($index)]);
        }

        $purchases = app(RafflePublicStats::class)->recentPurchases($raffle);

        $this->assertCount(RafflePublicStats::RECENT_PURCHASES_SIZE, $purchases);
        $this->assertSame(1, $purchases[0]['number']);
    }

    public function test_page_sends_purchase_alerts_only_when_the_owner_enables_them(): void
    {
        $ana = Customer::factory()->create(['name' => 'Ana Maria Souza', 'phone' => '18911112222', 'email' => 'ana@example.com']);
        $off = Raffle::factory()->withNumbers([1], Raffle::UNAVAILABLE, $ana->id)->create(['total_numbers' => 10]);
        $on = Raffle::factory()->withNumbers([1], Raffle::UNAVAILABLE, $ana->id)->create(['total_numbers' => 10, 'show_purchase_alerts' => true]);

        foreach (['mobile', 'desktop'] as $view) {
            $hidden = $this->get("/share/{$off->share_code}?view={$view}")->assertOk()->getContent();
            $this->assertSame([], $this->raffleDataFrom($hidden)['purchaseAlerts']);
            $this->assertStringNotContainsString('rafflePurchaseAlerts', $hidden);

            $shown = $this->get("/share/{$on->share_code}?view={$view}")->assertOk()->getContent();
            $alerts = $this->raffleDataFrom($shown)['purchaseAlerts'];
            $this->assertSame('Ana', $alerts[0]['name']);
            $this->assertStringContainsString('x-data="rafflePurchaseAlerts"', $shown);
            $this->assertStringNotContainsString('Souza', $shown);
            $this->assertStringNotContainsString('18911112222', $shown);
            $this->assertStringNotContainsString('ana@example.com', $shown);
        }
    }

    private function raffleDataFrom(string $html): array
    {
        $this->assertSame(1, preg_match('/window\.__RAFFLE__ = (\{.*\});/', $html, $match));

        return json_decode($match[1], true);
    }
}
