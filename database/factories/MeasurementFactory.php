<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Measurement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Measurement>
 */
class MeasurementFactory extends Factory
{
    protected $model = Measurement::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'label' => fake()->randomElement(['My Body', 'Formal', 'Casual', 'Wedding']) . ' ' . fake()->numberBetween(1, 100),
            'unit' => 'cm',
            'data' => [
                'upper_body' => [
                    'shoulder' => fake()->randomFloat(1, 35, 55),
                    'bust' => fake()->randomFloat(1, 75, 120),
                    'waist' => fake()->randomFloat(1, 60, 100),
                    'neck' => fake()->randomFloat(1, 30, 45),
                ],
                'lower_body' => [
                    'hips' => fake()->randomFloat(1, 80, 130),
                    'inseam' => fake()->randomFloat(1, 65, 90),
                ],
                'vertical' => [
                    'full_height' => fake()->randomFloat(1, 150, 195),
                ],
            ],
            'source' => 'manual',
            'is_default' => false,
        ];
    }

    public function default(): static
    {
        return $this->state(fn () => ['is_default' => true]);
    }

    public function aiPhoto(): static
    {
        return $this->state(fn () => ['source' => 'ai_photo']);
    }
}
