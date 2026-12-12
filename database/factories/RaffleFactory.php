<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Raffle;
use App\Models\RaffleNumber;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Raffle>
 */
class RaffleFactory extends Factory
{
    protected $model = Raffle::class;

    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'share_code' => Str::random(10),
            'title' => fake()->sentence(3),
            'number_price' => 10,
            'total_numbers' => 100,
            'status' => Raffle::STATUS_ACTIVE,
        ];
    }

    public function awaitingPayment(): static
    {
        return $this->state(['status' => Raffle::STATUS_AWAITING_PAYMENT]);
    }

    /** Suspensa pela gestão da plataforma. */
    public function suspended(string $reason = 'Denúncia em análise'): static
    {
        return $this->state(['suspended_at' => now(), 'suspended_reason' => $reason]);
    }

    /** Modelo "só quantidade": o servidor sorteia os números. */
    public function randomMode(): static
    {
        return $this->state(['selection_mode' => Raffle::MODE_RANDOM]);
    }

    /** Mínimo e máximo de números por reserva (max null = sem limite próprio). */
    public function withLimits(int $min, ?int $max = null): static
    {
        return $this->state(['min_per_order' => $min, 'max_per_order' => $max]);
    }

    /** Reserva manual expira depois de N minutos. */
    public function withExpiration(int $minutes): static
    {
        return $this->state(['reservation_minutes' => $minutes]);
    }

    /** Marca números com a situação informada (R/I) para o cliente informado. */
    public function withNumbers(array $numbers, string $situation, int $customerId): static
    {
        return $this->afterCreating(function (Raffle $raffle) use ($numbers, $situation, $customerId) {
            foreach ($numbers as $number) {
                RaffleNumber::query()->updateOrCreate(
                    ['raffle_id' => $raffle->id, 'number' => $number],
                    [
                        'situation' => $situation,
                        'customer_id' => $customerId,
                        'reserved_at' => now()->startOfMinute(),
                        'paid_at' => $situation === Raffle::UNAVAILABLE ? now() : null,
                    ],
                );
            }
        });
    }
}
