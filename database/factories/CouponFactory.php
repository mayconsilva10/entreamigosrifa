<?php

namespace Database\Factories;

use App\Models\Coupon;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Coupon>
 */
class CouponFactory extends Factory
{
    /**
     * Cupom ativo de 10% sem limite de usos nem validade.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('CUPOM-####??')),
            'discount_type' => Coupon::TYPE_PERCENT,
            'discount_value' => 10,
            'max_uses' => null,
            'expires_at' => null,
        ];
    }

    public function percent(float $value): static
    {
        return $this->state(['discount_type' => Coupon::TYPE_PERCENT, 'discount_value' => $value]);
    }

    public function fixed(float $value): static
    {
        return $this->state(['discount_type' => Coupon::TYPE_FIXED, 'discount_value' => $value]);
    }

    public function disabled(): static
    {
        return $this->state(['disabled_at' => now()]);
    }

    public function expired(): static
    {
        return $this->state(['expires_at' => now()->subDay()]);
    }

    public function maxUses(int $uses): static
    {
        return $this->state(['max_uses' => $uses]);
    }
}
