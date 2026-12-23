<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DeliveryStatus;
use App\Models\DeliveryLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliveryLog>
 */
class DeliveryLogFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'channel' => 'push',
            'category' => 'orders',
            'status' => DeliveryStatus::Sent,
            'cost_estimate_minor' => 0,
        ];
    }
}
