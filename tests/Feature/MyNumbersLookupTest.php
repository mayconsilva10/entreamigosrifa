<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Raffle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Tests\TestCase;

class MyNumbersLookupTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_must_identify_before_seeing_numbers(): void
    {
        $raffle = Raffle::factory()->create();

        $this->getJson("/share/{$raffle->share_code}/mine")->assertUnauthorized();
    }

    public function test_visitor_sees_only_own_paid_and_reserved_numbers_sorted(): void
    {
        $visitor = Customer::factory()->create(['name' => 'Maria Souza Lima']);
        $other = Customer::factory()->create();
        $raffle = Raffle::factory()
            ->withNumbers([40, 7], Raffle::RESERVED, $visitor->id)
            ->withNumbers([12, 3], Raffle::UNAVAILABLE, $visitor->id)
            ->withNumbers([5], Raffle::RESERVED, $other->id)
            ->withNumbers([6], Raffle::UNAVAILABLE, $other->id)
            ->create(['number_price' => 12.5]);

        $this->actingAs($visitor, 'website')
            ->getJson("/share/{$raffle->share_code}/mine")
            ->assertOk()
            ->assertJson([
                'customer' => ['id' => $visitor->id, 'name' => 'Maria Souza'],
                'reserved' => [7, 40],
                'paid' => [3, 12],
                'total_pay' => 25,
                'total_pay_label' => 'R$ 25,00',
            ]);
    }

    public function test_visitor_without_numbers_gets_empty_lists(): void
    {
        $visitor = Customer::factory()->create();
        $raffle = Raffle::factory()->create();

        $this->actingAs($visitor, 'website')
            ->getJson("/share/{$raffle->share_code}/mine")
            ->assertOk()
            ->assertJson(['reserved' => [], 'paid' => [], 'total_pay' => 0, 'pix_html' => null]);
    }

    public function test_reserved_numbers_show_the_real_reservation_deadline(): void
    {
        Date::setTestNow('2026-11-21 10:00:00');
        $visitor = Customer::factory()->create();
        $withExpiration = Raffle::factory()->withExpiration(30)->withNumbers([4], Raffle::RESERVED, $visitor->id)->create();
        $withoutExpiration = Raffle::factory()->withNumbers([4], Raffle::RESERVED, $visitor->id)->create();

        $this->actingAs($visitor, 'website')
            ->getJson("/share/{$withExpiration->share_code}/mine")
            ->assertOk()
            ->assertJsonPath('expires_at', Date::parse('2026-11-21 10:30:00')->toIso8601String());

        $this->actingAs($visitor, 'website')
            ->getJson("/share/{$withoutExpiration->share_code}/mine")
            ->assertOk()
            ->assertJsonPath('expires_at', null);
    }

    public function test_unknown_raffle_returns_not_found(): void
    {
        $visitor = Customer::factory()->create();

        $this->actingAs($visitor, 'website')->getJson('/share/nao-existe/mine')->assertNotFound();
    }
}
