<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ExternalPaymentMethod;
use App\Enums\ExternalPaymentStatus;
use App\Models\ExternalPayment;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExternalPayment>
 */
class ExternalPaymentFactory extends Factory
{
    protected $model = ExternalPayment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'recorded_by' => User::factory(),
            'amount' => fake()->numberBetween(5000, 50000),
            'method' => fake()->randomElement(ExternalPaymentMethod::cases()),
            'status' => ExternalPaymentStatus::Pending,
            'paid_at' => fake()->dateTimeBetween('-7 days', 'now')->format('Y-m-d'),
            'notes' => fake()->optional()->sentence(),
        ];
    }

    public function confirmed(): static
    {
        return $this->state(fn () => [
            'status' => ExternalPaymentStatus::Confirmed,
            'confirmed_by' => User::factory(),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn () => [
            'status' => ExternalPaymentStatus::Rejected,
            'confirmed_by' => User::factory(),
            'rejection_reason' => fake()->sentence(),
        ]);
    }

    public function cash(): static
    {
        return $this->state(fn () => ['method' => ExternalPaymentMethod::Cash]);
    }

    public function directMomo(): static
    {
        return $this->state(fn () => ['method' => ExternalPaymentMethod::DirectMomo]);
    }
}
