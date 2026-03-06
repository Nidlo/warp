<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\NotificationType;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Notification>
 */
class NotificationFactory extends Factory
{
    protected $model = Notification::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'type' => fake()->randomElement(NotificationType::cases()),
            'title' => fake()->sentence(4),
            'body' => fake()->sentence(8),
            'data' => null,
            'action_url' => null,
            'read_at' => null,
        ];
    }

    public function read(): static
    {
        return $this->state(fn () => ['read_at' => now()]);
    }

    public function forType(NotificationType $type): static
    {
        return $this->state(fn () => ['type' => $type]);
    }

    public function withData(array $data): static
    {
        return $this->state(fn () => ['data' => $data]);
    }

    public function withAction(string $url): static
    {
        return $this->state(fn () => ['action_url' => $url]);
    }
}
