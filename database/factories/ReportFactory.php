<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReportCategory;
use App\Enums\ReportStatus;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Report>
 */
class ReportFactory extends Factory
{
    protected $model = Report::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reporter_id' => User::factory(),
            // Target left blank — caller fills in via state methods or explicit override.
            'target_type' => User::class,
            'target_id' => User::factory(),
            'reason' => fake()->sentence(),
            'category' => ReportCategory::Spam,
            'status' => ReportStatus::Open,
            'resolution_notes' => null,
            'resolved_at' => null,
            'resolved_by' => null,
            'metadata' => [],
        ];
    }

    public function open(): static
    {
        return $this->state(fn () => ['status' => ReportStatus::Open]);
    }

    public function resolved(): static
    {
        return $this->state(fn () => [
            'status' => ReportStatus::Resolved,
            'resolved_at' => now(),
            'resolved_by' => User::factory(),
            'resolution_notes' => fake()->sentence(),
        ]);
    }

    public function dismissed(): static
    {
        return $this->state(fn () => [
            'status' => ReportStatus::Dismissed,
            'resolved_at' => now(),
            'resolved_by' => User::factory(),
        ]);
    }
}
