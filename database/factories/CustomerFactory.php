<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\GatewayAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'phone' => fake()->unique()->numerify('189########'),
        ];
    }

    /**
     * Dono com conta Mercado Pago (GatewayAccount::saveMercadoPago). Com access_token, é o OAuth conectado e a autorização
     * vence em 180 dias, salvo outro token_expires_at; só com manual_access_token, é o Access Token colado.
     *
     * @param  array{access_token?: string|null, refresh_token?: string|null, manual_access_token?: string|null}  $credentials
     * @param  array{external_account_id?: string|null, public_key?: string|null, token_expires_at?: mixed, token_error_at?: mixed}  $attributes
     */
    public function withMercadoPago(array $credentials = ['access_token' => 'OWNER-TOKEN'], array $attributes = ['external_account_id' => '123']): static
    {
        return $this->afterCreating(function (Customer $customer) use ($credentials, $attributes): void {
            if ((string) ($credentials['access_token'] ?? '') !== '') {
                $attributes += ['token_expires_at' => now()->addDays(180)];
            }

            GatewayAccount::saveMercadoPago($customer, $credentials, $attributes);
        });
    }
}
