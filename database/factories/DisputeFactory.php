<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Dispute>
 */
class DisputeFactory extends Factory
{
    protected $model = Dispute::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'opened_by' => User::factory(),
            'assigned_to' => null,
            'status' => DisputeStatus::Open,
            'resolution' => null,
            'amount' => null,
            'reason' => fake()->sentence(),
            'resolution_notes' => null,
            'opened_at' => now(),
            'resolved_at' => null,
            'closed_at' => null,
            'metadata' => [],
        ];
    }

    public function open(): static
    {
        return $this->state(fn () => ['status' => DisputeStatus::Open]);
    }

    public function investigating(): static
    {
        return $this->state(fn () => [
            'status' => DisputeStatus::Investigating,
            'assigned_to' => User::factory(),
        ]);
    }

    public function resolved(): static
    {
        return $this->state(fn () => [
            'status' => DisputeStatus::Resolved,
            'resolution' => DisputeResolution::NoAction,
            'resolved_at' => now(),
            'resolution_notes' => fake()->sentence(),
        ]);
    }

    public function closed(): static
    {
        return $this->state(fn () => [
            'status' => DisputeStatus::Closed,
            'resolution' => DisputeResolution::NoAction,
            'resolved_at' => now()->subHour(),
            'closed_at' => now(),
        ]);
    }

    public function refundResolution(): static
    {
        return $this->state(fn () => [
            'status' => DisputeStatus::Resolved,
            'resolution' => DisputeResolution::Refund,
            'resolved_at' => now(),
        ]);
    }
}
