<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NumberPayment>
 */
class NumberPaymentFactory extends Factory
{
    protected $model = NumberPayment::class;

    public function definition(): array
    {
        return [
            'raffle_id' => Raffle::factory(),
            'customer_id' => Customer::factory(),
            'method' => NumberPayment::METHOD_PIX,
            'status' => NumberPayment::STATUS_PENDING,
            'amount' => 20,
            'numbers' => [1, 2],
            'gateway_payment_id' => (string) fake()->unique()->numberBetween(100000, 999999),
            'qr_code' => 'PIX-COPIA-E-COLA',
            'qr_code_base64' => 'QUJD',
            'expires_at' => now()->addMinutes(30),
        ];
    }

    public function approved(): static
    {
        return $this->state(['status' => NumberPayment::STATUS_APPROVED, 'paid_at' => now(), 'gateway_status' => 'approved']);
    }

    public function pending(): static
    {
        return $this->state(['status' => NumberPayment::STATUS_PENDING, 'paid_at' => null, 'gateway_status' => 'pending']);
    }

    public function refunded(): static
    {
        return $this->state([
            'status' => NumberPayment::STATUS_REFUNDED,
            'paid_at' => now()->subDay(),
            'refunded_at' => now(),
            'gateway_status' => 'refunded',
            'issue' => NumberPayment::ISSUE_REFUNDED_AFTER_APPROVAL,
        ]);
    }

    /** @param  list<int>  $numbers */
    public function withIssue(string $issue = NumberPayment::ISSUE_NUMBERS_TAKEN, array $numbers = []): static
    {
        return $this->state(['issue' => $issue, 'issue_numbers' => $numbers === [] ? null : $numbers]);
    }
}
