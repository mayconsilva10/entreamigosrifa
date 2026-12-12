<?php

namespace Database\Factories;

use App\Models\PlatformGatewayAccount;
use App\Services\Gateways\Platform\AsaasPlatformGateway;
use App\Services\Gateways\Platform\MercadoPagoPlatformGateway;
use App\Services\Gateways\Platform\StripePlatformGateway;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Conta da plataforma num gateway (padrão: Mercado Pago ativo, com credenciais falsas).
 *
 * @extends Factory<PlatformGatewayAccount>
 */
class PlatformGatewayAccountFactory extends Factory
{
    protected $model = PlatformGatewayAccount::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'gateway' => MercadoPagoPlatformGateway::KEY,
            'credentials' => ['access_token' => 'APP_USR-'.fake()->sha1(), 'webhook_secret' => fake()->sha1()],
            'public_key' => 'APP_USR-'.fake()->uuid(),
            'external_account_id' => (string) fake()->numberBetween(100000, 999999),
            'is_active' => true,
            'connected_by' => null,
        ];
    }

    public function asaas(): static
    {
        return $this->state([
            'gateway' => AsaasPlatformGateway::KEY,
            'credentials' => ['api_key' => '$aact_hmlg_'.fake()->sha1(), 'webhook_token' => fake()->sha1()],
            'public_key' => null,
        ]);
    }

    public function stripe(): static
    {
        return $this->state([
            'gateway' => StripePlatformGateway::KEY,
            'credentials' => ['secret_key' => 'sk_test_'.fake()->sha1(), 'webhook_secret' => 'whsec_'.fake()->sha1()],
            'public_key' => null,
            'external_account_id' => 'acct_'.fake()->bothify('????????????????'),
        ]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
