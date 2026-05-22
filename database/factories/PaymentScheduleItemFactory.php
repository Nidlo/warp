<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaymentScheduleStage;
use App\Models\Order;
use App\Models\PaymentScheduleItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentScheduleItem>
 */
class PaymentScheduleItemFactory extends Factory
{
    protected $model = PaymentScheduleItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'stage' => PaymentScheduleStage::AtConfirmation,
            'percent_x100' => 5000, // 50.00%
            'amount_pesewas' => null,
            'position' => 0,
        ];
    }

    public function percent(int $percentX100, PaymentScheduleStage $stage): static
    {
        return $this->state(fn () => [
            'stage' => $stage,
            'percent_x100' => $percentX100,
            'amount_pesewas' => null,
        ]);
    }

    public function amount(int $pesewas, PaymentScheduleStage $stage): static
    {
        return $this->state(fn () => [
            'stage' => $stage,
            'percent_x100' => null,
            'amount_pesewas' => $pesewas,
        ]);
    }
}
