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
        // Random sensible adult measurements in canonical mm — legacy
        // `data` + `unit` columns were dropped in S1c.
        return [
            'user_id' => User::factory(),
            'label' => fake()->randomElement(['My Body', 'Formal', 'Casual', 'Wedding']).' '.fake()->numberBetween(1, 100),
            'data_mm' => [
                'upper_body' => [
                    'shoulder' => fake()->numberBetween(350, 550),
                    'bust' => fake()->numberBetween(750, 1200),
                    'waist' => fake()->numberBetween(600, 1000),
                    'neck' => fake()->numberBetween(300, 450),
                ],
                'lower_body' => [
                    'hips' => fake()->numberBetween(800, 1300),
                    'inseam' => fake()->numberBetween(650, 900),
                ],
                'vertical' => [
                    'full_height' => fake()->numberBetween(1500, 1950),
                ],
            ],
            'manual_overrides_mm' => [],
            'source' => 'manual',
            'is_default' => false,
            'confirmed_at' => now(),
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

    /**
     * Walk-in / orphan state: `user_id` is null, keyed by phone instead.
     * AuthService::linkOrphansByPhone rebinds at signup.
     */
    public function pending(string $phone = '+233241234567'): static
    {
        return $this->state(fn () => [
            'user_id' => null,
            'pending_client_phone' => $phone,
            'is_default' => false,
        ]);
    }
}
