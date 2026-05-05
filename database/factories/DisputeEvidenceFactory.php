<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DisputeEvidence>
 */
class DisputeEvidenceFactory extends Factory
{
    protected $model = DisputeEvidence::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'dispute_id' => Dispute::factory(),
            'uploaded_by' => User::factory(),
            'kind' => 'image',
            'imagekit_url' => 'https://ik.imagekit.io/snad/disputes/'.fake()->uuid().'.jpg',
            'imagekit_file_id' => fake()->uuid(),
            'message_snapshot' => null,
            'caption' => fake()->sentence(),
            'created_at' => now(),
        ];
    }

    public function messageSnapshot(): static
    {
        return $this->state(fn () => [
            'kind' => 'message_snapshot',
            'imagekit_url' => null,
            'imagekit_file_id' => null,
            'message_snapshot' => [
                'message_id' => fake()->uuid(),
                'sender_id' => fake()->uuid(),
                'body' => fake()->paragraph(),
                'sent_at' => now()->subDay()->toIso8601String(),
            ],
        ]);
    }
}
