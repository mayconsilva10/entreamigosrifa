<?php

namespace Database\Factories;

use App\Enums\PlatformRole;
use App\Models\PlatformAdmin;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlatformAdmin>
 */
class PlatformAdminFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => 'senha-segura-123',
            'role' => PlatformRole::Owner,
        ];
    }

    public function finance(): static
    {
        return $this->state(['role' => PlatformRole::Finance]);
    }

    public function support(): static
    {
        return $this->state(['role' => PlatformRole::Support]);
    }

    public function disabled(): static
    {
        return $this->state(['disabled_at' => now()]);
    }
}
