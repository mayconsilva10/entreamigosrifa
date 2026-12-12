<?php

namespace Database\Factories;

use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\Platform\MercadoPagoPlatformGateway;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tarifa de liberação paga à plataforma (aprovada, com o valor no payload como o Mercado Pago devolve).
 *
 * @extends Factory<Transaction>
 */
class TransactionFactory extends Factory
{
    protected $model = Transaction::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'raffle_id' => Raffle::factory(),
            'gateway' => MercadoPagoPlatformGateway::KEY,
            'status' => 'approved',
            'gateway_status' => GatewayPaymentStatus::Approved->value,
            'gateway_reference' => (string) fake()->unique()->numberBetween(100000, 999999),
            'payload' => json_encode(['total_paid_amount' => 10]),
        ];
    }

    /** Valor pago informado pelo gateway. */
    public function amount(float $amount): static
    {
        return $this->state(['payload' => json_encode(['total_paid_amount' => $amount])]);
    }

    public function pending(): static
    {
        return $this->state(['status' => 'pending', 'gateway_status' => GatewayPaymentStatus::Pending->value]);
    }
}
