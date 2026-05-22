<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentScheduleStage;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One installment in an order's payment schedule.
 *
 * Either percent_x100 or amount_pesewas is set, never both. The total
 * across all items for an order must equal Order::confirmed_price - this
 * invariant is enforced by SetPaymentSchedule, not at the DB level,
 * because the price may be set after the schedule is drafted.
 */
class PaymentScheduleItem extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'stage',
        'percent_x100',
        'amount_pesewas',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stage' => PaymentScheduleStage::class,
            'percent_x100' => 'integer',
            'amount_pesewas' => 'integer',
            'position' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Resolve the pesewa value of this installment given the order's
     * confirmed_price. Percent items round to the nearest pesewa.
     */
    public function resolvePesewas(int $confirmedPrice): int
    {
        if ($this->amount_pesewas !== null) {
            return (int) $this->amount_pesewas;
        }
        if ($this->percent_x100 !== null) {
            return (int) round(($confirmedPrice * $this->percent_x100) / 10_000);
        }

        return 0;
    }

    protected function stageValue(): Attribute
    {
        return Attribute::get(function (): string {
            /** @var PaymentScheduleStage $stage */
            $stage = $this->stage;

            return $stage->value;
        });
    }

    protected function stageLabel(): Attribute
    {
        return Attribute::get(function (): string {
            /** @var PaymentScheduleStage $stage */
            $stage = $this->stage;

            return $stage->label();
        });
    }
}
