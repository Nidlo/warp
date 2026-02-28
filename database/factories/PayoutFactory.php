<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payout>
 */
class PayoutFactory extends Factory
{
    protected $model = Payout::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $grossAmount = fake()->numberBetween(5000, 50000);
        $feeRate = 10;
        $fee = (int) ceil($grossAmount * $feeRate / 100);
        $net = $grossAmount - $fee;

        return [
            'payment_id' => Payment::factory(),
            'designer_id' => User::factory(),
            'order_id' => Order::factory(),
            'gross_amount' => $grossAmount,
            'platform_fee' => $fee,
            'fee_rate' => $feeRate,
            'net_amount' => $net,
            'provider' => 'moolre',
            'status' => 'pending',
            'reference' => 'PAYOUT-' . substr(fake()->uuid(), 0, 8) . '-' . time() . fake()->randomNumber(4),
            'recipient_phone' => '+233' . fake()->numerify('#########'),
            'recipient_network' => 'mtn',
            'recipient_name' => fake()->name(),
        ];
    }

    public function processing(): static
    {
        return $this->state(fn () => ['status' => 'processing']);
    }

    public function success(): static
    {
        return $this->state(fn () => [
            'status' => 'success',
            'transferred_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn () => ['status' => 'failed']);
    }
}
