<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Raffle;
use App\Models\RaffleNumberEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RaffleNumberEvent>
 */
class RaffleNumberEventFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'raffle_id' => Raffle::factory(),
            'customer_id' => Customer::factory(),
            'type' => RaffleNumberEvent::CANCELLED,
            'numbers' => [fake()->numberBetween(1, 100)],
        ];
    }
}
