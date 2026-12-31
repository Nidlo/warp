<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\OrderOfferState;
use App\Models\Order;
use App\Models\OrderOffer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderOffer>
 */
class OrderOfferFactory extends Factory
{
    protected $model = OrderOffer::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'author_id' => null,
            'amount' => fake()->numberBetween(10000, 100000),
            'state' => OrderOfferState::Open,
        ];
    }
}
