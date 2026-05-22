<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaymentLinkStatus;
use App\Models\Order;
use App\Models\PaymentLink;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentLink>
 */
class PaymentLinkFactory extends Factory
{
    protected $model = PaymentLink::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'schedule_item_id' => null,
            'label' => fake()->randomElement(['Deposit', 'Balance', 'Full payment']),
            'amount_pesewas' => fake()->numberBetween(10_000, 200_000),
            'token' => PaymentLink::generateToken(),
            'status' => PaymentLinkStatus::Active,
        ];
    }

    public function used(): static
    {
        return $this->state(fn () => [
            'status' => PaymentLinkStatus::Used,
            'used_at' => now(),
        ]);
    }

    public function revoked(): static
    {
        return $this->state(fn () => [
            'status' => PaymentLinkStatus::Revoked,
        ]);
    }
}
