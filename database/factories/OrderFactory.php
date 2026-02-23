<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'client_id' => User::factory()->client(),
            'designer_id' => User::factory()->designer(),
            'blueprint' => [
                'garment_type' => 'dress',
                'occasion' => 'wedding',
                'design_details' => [
                    'neckline' => 'v_neck',
                    'sleeve_style' => 'long',
                    'length' => 'floor',
                    'fit' => 'fitted',
                ],
                'fabric_type' => 'lace',
            ],
            'status' => 'pending',
            'budget_min' => fake()->numberBetween(10000, 30000),
            'budget_max' => fake()->numberBetween(30000, 100000),
            'deadline' => now()->addDays(14),
            'is_rush' => false,
        ];
    }

    public function rush(): static
    {
        return $this->state(fn () => [
            'deadline' => now()->addDays(5),
            'is_rush' => true,
        ]);
    }
}
