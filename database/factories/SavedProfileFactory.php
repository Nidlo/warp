<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SavedProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedProfile>
 */
class SavedProfileFactory extends Factory
{
    protected $model = SavedProfile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'designer_id' => User::factory()->designer(),
        ];
    }
}
