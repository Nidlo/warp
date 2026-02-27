<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderUpdate;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderUpdate>
 */
class OrderUpdateFactory extends Factory
{
    protected $model = OrderUpdate::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'from_status' => OrderStatus::Pending,
            'to_status' => OrderStatus::Confirmed,
            'notes' => fake()->optional()->sentence(),
            'photos' => null,
            'updated_by' => User::factory(),
        ];
    }
}
