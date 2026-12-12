<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use App\Models\RaffleNumberEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Expiração da reserva manual (raffles:release-expired-reservations): libera as reservas vencidas,
 * mantém as do prazo, as com pagamento vivo/aprovado, as pagas e as das rifas sem expiração ou encerradas.
 */
class ReleaseExpiredReservationsTest extends TestCase
{
    use RefreshDatabase;

    private Customer $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = Customer::factory()->create();
    }

    private function reserve(Raffle $raffle, int $number, int $minutesAgo, string $situation = Raffle::RESERVED, ?int $customerId = null): void
    {
        RaffleNumber::query()->create([
            'raffle_id' => $raffle->id,
            'number' => $number,
            'situation' => $situation,
            'customer_id' => $customerId ?? $this->buyer->id,
            'reserved_at' => now()->subMinutes($minutesAgo)->startOfMinute(),
        ]);
    }

    private function taken(Raffle $raffle): array
    {
        return $raffle->takenNumbers()->orderBy('number')->pluck('number')->map(fn ($number) => (int) $number)->all();
    }

    private function releaseExpired(): void
    {
        $this->artisan('raffles:release-expired-reservations')->assertSuccessful();
    }

    public function test_releases_reservations_past_the_raffle_expiration(): void
    {
        $raffle = Raffle::factory()->withExpiration(30)->create();
        $other = Customer::factory()->create();
        $this->reserve($raffle, 1, 45);
        $this->reserve($raffle, 2, 31, customerId: $other->id);

        $this->artisan('raffles:release-expired-reservations')
            ->expectsOutputToContain('Números liberados: 2.')
            ->assertSuccessful();

        $this->assertSame([], $this->taken($raffle));
        $this->assertSame(2, RaffleNumberEvent::query()->where('raffle_id', $raffle->id)->where('type', RaffleNumberEvent::EXPIRED)->count());
        $this->assertSame([1], RaffleNumberEvent::query()->where('customer_id', $this->buyer->id)->value('numbers'));
    }

    public function test_keeps_reservations_within_the_deadline_and_paid_numbers(): void
    {
        $raffle = Raffle::factory()->withExpiration(60)->create();
        $this->reserve($raffle, 1, 30);
        $this->reserve($raffle, 2, 90, Raffle::UNAVAILABLE);
        $this->reserve($raffle, 3, 90);

        $this->releaseExpired();

        $this->assertSame([1, 2], $this->taken($raffle));
    }

    public function test_keeps_numbers_of_a_live_or_approved_payment(): void
    {
        $raffle = Raffle::factory()->withExpiration(30)->create();
        foreach ([1, 2, 3, 4, 5] as $number) {
            $this->reserve($raffle, $number, 120);
        }
        $base = ['raffle_id' => $raffle->id, 'customer_id' => $this->buyer->id];
        NumberPayment::factory()->pending()->create($base + ['numbers' => [1]]);
        // Pendente vencido: ainda não foi conferido no gateway, então segura a reserva
        NumberPayment::factory()->pending()->create($base + ['numbers' => [2], 'expires_at' => now()->subHour()]);
        NumberPayment::factory()->approved()->create($base + ['numbers' => [3]]);
        NumberPayment::factory()->create($base + ['numbers' => [4], 'status' => NumberPayment::STATUS_EXPIRED, 'expires_at' => now()->subHour()]);

        $this->releaseExpired();

        $this->assertSame([1, 2, 3], $this->taken($raffle));
    }

    public function test_ignores_raffles_without_expiration_finished_or_suspended(): void
    {
        $withoutExpiration = Raffle::factory()->create();
        $finished = Raffle::factory()->withExpiration(30)->create(['status' => Raffle::STATUS_FINISHED]);
        $suspended = Raffle::factory()->withExpiration(30)->suspended()->create();
        foreach ([$withoutExpiration, $finished, $suspended] as $raffle) {
            $this->reserve($raffle, 1, 600);
        }

        $this->releaseExpired();

        $this->assertSame([1], $this->taken($withoutExpiration));
        $this->assertSame([1], $this->taken($finished));
        $this->assertSame([1], $this->taken($suspended));
    }

    public function test_skips_buyer_whose_lock_is_held(): void
    {
        $raffle = Raffle::factory()->withExpiration(30)->create();
        $this->reserve($raffle, 1, 45);
        $lock = Cache::lock(NumberPayment::buyerLockKey($raffle->id, $this->buyer->id), 30);
        $lock->get();

        $this->releaseExpired();
        $this->assertSame([1], $this->taken($raffle));

        $lock->release();
        $this->releaseExpired();
        $this->assertSame([], $this->taken($raffle));
    }

    public function test_is_scheduled_every_five_minutes(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('raffles:release-expired-reservations')
            ->assertSuccessful();
    }
}
