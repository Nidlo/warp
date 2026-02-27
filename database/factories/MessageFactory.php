<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Message>
 */
class MessageFactory extends Factory
{
    protected $model = Message::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'conversation_id' => Conversation::factory(),
            'sender_id' => fn (array $attributes) => Conversation::find($attributes['conversation_id'])?->designer_id,
            'body' => fake()->sentence(),
            'media_url' => null,
            'media_type' => null,
            'read_at' => null,
        ];
    }

    public function fromClient(): static
    {
        return $this->state(fn (array $attributes) => [
            'sender_id' => Conversation::find($attributes['conversation_id'])?->client_id,
        ]);
    }

    public function withImage(): static
    {
        return $this->state(fn () => [
            'media_url' => 'https://ik.imagekit.io/snad/test/sample.jpg',
            'media_type' => 'image',
        ]);
    }

    public function read(): static
    {
        return $this->state(fn () => [
            'read_at' => now(),
        ]);
    }
}
