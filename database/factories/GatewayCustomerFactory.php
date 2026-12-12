<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\GatewayCustomer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GatewayCustomer>
 */
class GatewayCustomerFactory extends Factory
{
    protected $model = GatewayCustomer::class;

    public function definition(): array
    {
        return [
            'gateway_account_id' => GatewayAccount::factory(),
            'customer_id' => Customer::factory(),
            'external_account_id' => (string) fake()->uuid(),
            'external_customer_id' => 'cus_'.fake()->bothify('############'),
        ];
    }
}
