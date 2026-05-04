<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PlatformFeeOverride;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlatformFeeOverride>
 */
class PlatformFeeOverrideFactory extends Factory
{
    protected $model = PlatformFeeOverride::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'designer_id' => User::factory()->designer(),
            'rate' => fake()->numberBetween(0, 20),
            'reason' => fake()->sentence(),
            'set_by' => User::factory(),
        ];
    }
}
