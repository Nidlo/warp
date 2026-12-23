<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'phone' => '+233'.fake()->unique()->numerify('2########'),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
            'is_verified' => true,
            'country_code' => 'GH',
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
            'phone_verified_at' => null,
            'is_verified' => false,
        ]);
    }

    /**
     * A user suited for designer role (city + onboarded).
     * Pair with DesignerProfile::factory()->create(['user_id' => $user->id]) for a full designer.
     */
    public function designer(): static
    {
        return $this->state(fn (array $attributes) => [
            'city' => fake()->randomElement(['Accra', 'Kumasi', 'Takoradi', 'Cape Coast', 'Tamale']),
            'onboarded_at' => now(),
        ]);
    }

    /**
     * A user who is a client (no designer profile, just a regular user).
     */
    public function client(): static
    {
        return $this->state(fn (array $attributes) => [
            'onboarded_at' => now(),
        ]);
    }

    /**
     * An account from before email sign-in: a verified phone and no email.
     */
    public function phoneOnly(): static
    {
        return $this->state(fn (array $attributes) => [
            'email' => null,
            'email_verified_at' => null,
        ]);
    }

    public function withLocation(): static
    {
        return $this->state(fn (array $attributes) => [
            'location_lat' => fake()->latitude(4.5, 11.0),
            'location_lng' => fake()->longitude(-3.5, 1.2),
        ]);
    }
}
