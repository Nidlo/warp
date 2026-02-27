<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderMaterial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderMaterial>
 */
class OrderMaterialFactory extends Factory
{
    protected $model = OrderMaterial::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'name' => fake()->randomElement(['Ankara fabric', 'Lace trim', 'Buttons', 'Zipper', 'Thread', 'Lining fabric']),
            'unit_cost' => fake()->numberBetween(500, 5000),
            'quantity' => fake()->numberBetween(1, 5),
            'is_purchased' => false,
        ];
    }

    public function purchased(): static
    {
        return $this->state(fn () => ['is_purchased' => true]);
    }
}
