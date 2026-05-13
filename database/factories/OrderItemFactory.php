<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    protected $model = OrderItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'item_type' => 'material',
            'name' => fake()->randomElement(['Ankara fabric', 'Lace trim', 'Buttons', 'Zipper', 'Thread', 'Lining fabric']),
            'description' => null,
            'metadata' => null,
            'unit_cost' => fake()->numberBetween(500, 5000),
            'quantity' => fake()->numberBetween(1, 5),
            'is_purchased' => false,
        ];
    }

    public function purchased(): static
    {
        return $this->state(fn () => ['is_purchased' => true]);
    }

    public function withMetadata(): static
    {
        return $this->state(fn () => [
            'metadata' => [
                ['label' => 'Supplier', 'value' => 'Makola Market'],
                ['label' => 'Colour', 'value' => 'Royal blue'],
            ],
        ]);
    }
}
