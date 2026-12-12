<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Services\Gateways\MercadoPagoGateway;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GatewayAccount>
 */
class GatewayAccountFactory extends Factory
{
    protected $model = GatewayAccount::class;

    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'gateway' => MercadoPagoGateway::KEY,
            'external_account_id' => (string) fake()->unique()->numberBetween(100000, 999999),
            'credentials' => ['access_token' => 'APP_USR-'.fake()->sha1()],
            'public_key' => 'APP_USR-'.fake()->uuid(),
            'token_expires_at' => now()->addDays(180),
            'token_error_at' => null,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    public function tokenRejected(): static
    {
        return $this->state(['token_error_at' => now()]);
    }
}
