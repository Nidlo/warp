<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'payer_id' => User::factory(),
            'amount' => fake()->numberBetween(5000, 50000),
            'currency' => 'GHS',
            'type' => 'deposit',
            'method' => 'momo_mtn',
            'status' => 'pending',
            'reference' => 'STITCH-' . substr(fake()->uuid(), 0, 8) . '-' . time() . fake()->randomNumber(4),
            'provider' => 'moolre',
        ];
    }

    public function deposit(): static
    {
        return $this->state(fn () => ['type' => 'deposit']);
    }

    public function balance(): static
    {
        return $this->state(fn () => ['type' => 'balance']);
    }

    public function success(): static
    {
        return $this->state(fn () => [
            'status' => 'success',
            'paid_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn () => ['status' => 'failed']);
    }

    public function card(): static
    {
        return $this->state(fn () => ['method' => 'card']);
    }

    public function momoMtn(): static
    {
        return $this->state(fn () => ['method' => 'momo_mtn']);
    }

    public function moolre(): static
    {
        return $this->state(fn () => ['provider' => 'moolre']);
    }

    public function paystack(): static
    {
        return $this->state(fn () => ['provider' => 'paystack']);
    }
}
