<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\User;
use App\Models\VerificationDocument;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VerificationDocument>
 */
class VerificationDocumentFactory extends Factory
{
    protected $model = VerificationDocument::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->designer(),
            'type' => fake()->randomElement(DocumentType::cases()),
            'document_url' => 'https://ik.imagekit.io/snad/verification/'.fake()->uuid().'.jpg',
            'document_public_id' => 'verification/'.fake()->uuid(),
            'status' => DocumentStatus::Pending,
            'rejection_reason' => null,
            'reviewed_at' => null,
            'reviewed_by' => null,
        ];
    }

    public function approved(): static
    {
        return $this->state(fn () => [
            'status' => DocumentStatus::Approved,
            'reviewed_at' => now(),
            'reviewed_by' => User::factory(),
        ]);
    }

    public function rejected(string $reason = 'unreadable: photo too blurry'): static
    {
        return $this->state(fn () => [
            'status' => DocumentStatus::Rejected,
            'rejection_reason' => $reason,
            'reviewed_at' => now(),
            'reviewed_by' => User::factory(),
        ]);
    }
}
