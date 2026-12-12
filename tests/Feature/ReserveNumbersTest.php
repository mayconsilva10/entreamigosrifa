<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Tests\TestCase;

class ReserveNumbersTest extends TestCase
{
    use RefreshDatabase;

    private function numberOf(Raffle $raffle, int $number): object
    {
        return $raffle->takenNumbers()->where('number', $number)->first()?->toLegacy() ?? RaffleNumber::availableLegacy($number);
    }

    public function test_visitor_reserves_selected_numbers_in_one_request(): void
    {
        Date::setTestNow('2026-11-21 10:00:00');
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->create(['number_price' => 12.5]);

        $response = $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [3, 7, 42]]);

        $response->assertOk()->assertJson([
            'reserved' => [3, 7, 42],
            'conflicts' => [],
            'my_reserved' => [3, 7, 42],
            'total_pay' => 37.5,
            'total_pay_label' => 'R$ 37,50',
            'expires_at' => null,
        ]);
        $this->assertStringContainsString('PIX', strtoupper((string) $response->json('pix_html')));

        foreach ([3, 7, 42] as $number) {
            $item = $this->numberOf($raffle, $number);
            $this->assertSame(Raffle::RESERVED, $item->situation);
            $this->assertSame($visitor->id, $item->customer_id);
        }
        $this->assertSame(Raffle::AVAILABLE, $this->numberOf($raffle, 4)->situation);
    }

    public function test_numbers_taken_by_others_or_paid_are_returned_as_conflicts(): void
    {
        $visitor = Customer::factory()->create();
        $other = Customer::factory()->create();
        $raffle = Raffle::factory()
            ->withNumbers([5], Raffle::RESERVED, $other->id)
            ->withNumbers([6], Raffle::UNAVAILABLE, $other->id)
            ->create();

        $response = $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [5, 6, 8, 999]]);

        $response->assertOk()
            ->assertJsonPath('reserved', [8])
            ->assertJsonPath('conflicts', [5, 6, 999]);

        $this->assertSame($other->id, $this->numberOf($raffle, 5)->customer_id);
        $this->assertSame(Raffle::UNAVAILABLE, $this->numberOf($raffle, 6)->situation);
    }

    public function test_total_is_calculated_on_the_server_including_previous_reservations(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()
            ->withNumbers([1, 2], Raffle::RESERVED, $visitor->id)
            ->create(['number_price' => 10]);

        $response = $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [2, 9], 'total_pay' => 1]);

        $response->assertOk()
            ->assertJsonPath('reserved', [2, 9])
            ->assertJsonPath('my_reserved', [1, 2, 9])
            ->assertJsonPath('total_pay', 30);
    }

    public function test_disputed_number_goes_to_the_first_visitor_and_comes_back_as_conflict_to_the_second(): void
    {
        $first = Customer::factory()->create();
        $second = Customer::factory()->create();
        $raffle = Raffle::factory()->create(['number_price' => 5]);

        $this->actingAs($first, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [10, 11]])
            ->assertOk()
            ->assertJsonPath('reserved', [10, 11]);

        $this->actingAs($second, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [11, 12]])
            ->assertOk()
            ->assertJsonPath('reserved', [12])
            ->assertJsonPath('conflicts', [11])
            ->assertJsonPath('my_reserved', [12])
            ->assertJsonPath('total_pay', 5);

        $this->assertSame($first->id, $this->numberOf($raffle, 11)->customer_id);
        $this->assertSame($second->id, $this->numberOf($raffle, 12)->customer_id);
    }

    public function test_conflicts_only_request_keeps_the_raffle_untouched(): void
    {
        $visitor = Customer::factory()->create();
        $other = Customer::factory()->create();
        $raffle = Raffle::factory()->withNumbers([4], Raffle::RESERVED, $other->id)->create();
        $before = $raffle->takenNumbers()->get()->toArray();

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [4]])
            ->assertOk()
            ->assertJsonPath('reserved', [])
            ->assertJsonPath('conflicts', [4])
            ->assertJsonPath('expires_at', null)
            ->assertJsonPath('pix_html', null);

        $this->assertSame($before, $raffle->takenNumbers()->get()->toArray());
    }

    public function test_price_tampered_by_the_client_is_ignored(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->create(['number_price' => 20]);

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", [
                'numbers' => [1, 2],
                'price' => 0.01,
                'number_price' => 0.01,
                'total_pay' => 0.02,
            ])
            ->assertOk()
            ->assertJsonPath('total_pay', 40)
            ->assertJsonPath('total_pay_label', 'R$ 40,00');

        $this->assertEquals(20, $raffle->fresh()->number_price);
    }

    public function test_large_raffle_stores_only_taken_numbers(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->create(['total_numbers' => 1_000_000]);

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [1, 999_999, 1_000_000]])
            ->assertOk()
            ->assertJsonPath('reserved', [1, 999_999, 1_000_000]);

        $this->assertSame(3, $raffle->takenNumbers()->count());
        $this->assertSame(999_997, $raffle->availableCount());

        $status = $raffle->statusString();
        $this->assertSame(1_000_000, strlen($status));
        $this->assertSame('R', $status[0]);
        $this->assertSame('D', $status[1]);
        $this->assertSame('RR', substr($status, -2));
    }

    public function test_toggle_reserves_and_releases_own_number(): void
    {
        $visitor = Customer::factory()->create();
        $other = Customer::factory()->create();
        $raffle = Raffle::factory()->withNumbers([8], Raffle::UNAVAILABLE, $other->id)->create(['number_price' => 5]);
        $url = "/api/v1/setNumberCustomer/{$raffle->share_code}/{$visitor->id}";

        $this->actingAs($visitor, 'website')->postJson($url, ['id' => 3])
            ->assertOk()
            ->assertJson(['status' => 1, 'number' => 3, 'total_pay' => 5]);
        $this->assertSame(Raffle::RESERVED, $this->numberOf($raffle, 3)->situation);

        $this->actingAs($visitor, 'website')->postJson($url, ['id' => 3])->assertOk()->assertJson(['status' => 1, 'total_pay' => 0]);
        $this->assertSame(Raffle::AVAILABLE, $this->numberOf($raffle, 3)->situation);

        $this->actingAs($visitor, 'website')->postJson($url, ['id' => 8])->assertOk()->assertJson(['status' => 2]);
        $this->actingAs($visitor, 'website')->postJson($url, ['id' => 101])->assertOk()->assertJson(['status' => 2]);
        $this->assertSame($other->id, $this->numberOf($raffle, 8)->customer_id);
    }

    public function test_guest_receives_401_asking_for_registration(): void
    {
        $raffle = Raffle::factory()->create();

        $this->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [1]])
            ->assertUnauthorized()
            ->assertJsonPath('needs_register', true);

        $this->assertSame(Raffle::AVAILABLE, $this->numberOf($raffle, 1)->situation);
    }

    public function test_invalid_selection_is_rejected(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->create();

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [1, 1, 'x']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['numbers.0', 'numbers.2']);

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('numbers');
    }

    public function test_raffle_not_active_returns_404(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->awaitingPayment()->create();

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [1]])
            ->assertNotFound();
    }

    public function test_expires_at_follows_the_raffle_reservation_minutes(): void
    {
        Date::setTestNow('2026-11-21 10:00:00');
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->withExpiration(60)->create();

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [1]])
            ->assertOk()
            ->assertJsonPath('expires_at', Date::now()->addMinutes(60)->toIso8601String());
    }

    public function test_expires_at_follows_the_oldest_reservation_of_the_visitor(): void
    {
        Date::setTestNow('2026-11-21 10:00:00');
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->withExpiration(60)->withNumbers([1], Raffle::RESERVED, $visitor->id)->create();
        Date::setTestNow('2026-11-21 10:20:00');

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [2]])
            ->assertOk()
            ->assertJsonPath('my_reserved', [1, 2])
            ->assertJsonPath('expires_at', Date::parse('2026-11-21 11:00:00')->toIso8601String());
    }

    public function test_order_below_the_minimum_is_rejected(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->withLimits(3)->create();

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [1, 2]])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Reserve ao menos 3 números.')
            ->assertJsonValidationErrors('numbers');

        $this->assertSame(0, $raffle->takenNumbers()->count());

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [1, 2, 3]])
            ->assertOk()
            ->assertJsonPath('reserved', [1, 2, 3]);
    }

    public function test_maximum_counts_numbers_already_reserved_by_the_visitor(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()
            ->withLimits(1, 3)
            ->withNumbers([1, 2], Raffle::RESERVED, $visitor->id)
            ->create();

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [3, 4]])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Você pode reservar no máximo 3 números nesta rifa.');

        $this->assertSame(Raffle::AVAILABLE, $this->numberOf($raffle, 3)->situation);

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [1, 2, 3]])
            ->assertOk()
            ->assertJsonPath('my_reserved', [1, 2, 3]);
    }

    public function test_random_mode_refuses_manual_pick(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->randomMode()->create();

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [5]])
            ->assertUnprocessable()
            ->assertJsonPath('message', __('raffle.random_mode_only'));

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/setNumberCustomer/{$raffle->share_code}/{$visitor->id}", ['id' => 5])
            ->assertOk()
            ->assertJson(['status' => 2]);

        $this->assertSame(0, $raffle->takenNumbers()->count());
    }

    public function test_reserve_random_picks_distinct_free_numbers(): void
    {
        $visitor = Customer::factory()->create();
        $other = Customer::factory()->create();
        $raffle = Raffle::factory()
            ->randomMode()
            ->withNumbers(range(1, 15), Raffle::UNAVAILABLE, $other->id)
            ->create(['total_numbers' => 20, 'number_price' => 2]);

        $response = $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveRandom/{$raffle->share_code}", ['quantity' => 4]);

        $response->assertOk()
            ->assertJsonPath('conflicts', [])
            ->assertJsonPath('total_pay', 8);

        $reserved = $response->json('reserved');
        $this->assertCount(4, $reserved);
        $this->assertSame($reserved, array_values(array_unique($reserved)));
        foreach ($reserved as $number) {
            $this->assertGreaterThan(15, $number);
            $this->assertLessThanOrEqual(20, $number);
            $this->assertSame($visitor->id, $this->numberOf($raffle, $number)->customer_id);
        }
        $this->assertSame($reserved, $response->json('my_reserved'));
    }

    public function test_reserve_random_works_on_large_raffles(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->create(['total_numbers' => 1_000_000]);

        $reserved = $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveRandom/{$raffle->share_code}", ['quantity' => 10])
            ->assertOk()
            ->json('reserved');

        $this->assertCount(10, array_unique($reserved));
        $this->assertSame(10, $raffle->takenNumbers()->where('customer_id', $visitor->id)->count());
    }

    public function test_reserve_random_stops_when_numbers_run_out(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->create(['total_numbers' => 3]);

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveRandom/{$raffle->share_code}", ['quantity' => 3])
            ->assertOk()
            ->assertJsonPath('reserved', [1, 2, 3]);

        $this->actingAs(Customer::factory()->create(), 'website')
            ->postJson("/api/v1/reserveRandom/{$raffle->share_code}", ['quantity' => 1])
            ->assertOk()
            ->assertJsonPath('reserved', [])
            ->assertJsonPath('expires_at', null);
    }

    public function test_reserve_random_respects_limits(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()
            ->randomMode()
            ->withLimits(2, 5)
            ->withNumbers([1, 2, 3], Raffle::RESERVED, $visitor->id)
            ->create();

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveRandom/{$raffle->share_code}", ['quantity' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveRandom/{$raffle->share_code}", ['quantity' => 3])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Você pode reservar no máximo 5 números nesta rifa.');

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveRandom/{$raffle->share_code}", ['quantity' => 2])
            ->assertOk();

        $this->assertSame(5, $raffle->takenNumbers()->where('customer_id', $visitor->id)->count());
    }

    public function test_reserve_random_is_refused_when_raffle_does_not_allow_it(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->create(['allow_random' => false]);

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveRandom/{$raffle->share_code}", ['quantity' => 2])
            ->assertUnprocessable()
            ->assertJsonPath('message', __('raffle.random_not_allowed'));

        $this->assertSame(0, $raffle->takenNumbers()->count());
    }

    public function test_guest_reserve_random_receives_401(): void
    {
        $raffle = Raffle::factory()->randomMode()->create();

        $this->postJson("/api/v1/reserveRandom/{$raffle->share_code}", ['quantity' => 1])
            ->assertUnauthorized()
            ->assertJsonPath('needs_register', true);
    }

    public function test_raffle_requiring_email_asks_for_it_before_reserving(): void
    {
        $visitor = Customer::factory()->create(['email' => null]);
        $raffle = Raffle::factory()->create(['require_email' => true]);

        foreach (['reserveNumbers' => ['numbers' => [1]], 'reserveRandom' => ['quantity' => 1]] as $endpoint => $payload) {
            $this->actingAs($visitor, 'website')
                ->postJson("/api/v1/{$endpoint}/{$raffle->share_code}", $payload)
                ->assertUnprocessable()
                ->assertJsonPath('needs_email', true);
        }
        $this->assertSame(0, $raffle->takenNumbers()->count());

        $visitor->update(['email' => 'ana@example.com']);

        $this->actingAs($visitor, 'website')
            ->postJson("/api/v1/reserveNumbers/{$raffle->share_code}", ['numbers' => [1]])
            ->assertOk()
            ->assertJsonPath('reserved', [1]);
    }
}
