<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ContactChannelType;
use App\Models\ContactChannel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContactChannel>
 */
class ContactChannelFactory extends Factory
{
    protected $model = ContactChannel::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'channel' => ContactChannelType::Telegram,
            'identifier' => (string) fake()->unique()->numberBetween(100000000, 999999999),
            'verified_at' => now(),
            'is_primary' => false,
            'metadata' => ['username' => fake()->userName()],
            'consent_source' => 'connect',
        ];
    }

    public function whatsapp(): static
    {
        return $this->state(fn () => [
            'channel' => ContactChannelType::Whatsapp,
            'identifier' => '+233'.fake()->unique()->numerify('2########'),
            'metadata' => null,
        ]);
    }
}
