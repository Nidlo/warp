<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderOfferState;
use Database\Factories\OrderOfferFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A price, and optionally a deadline, one side of an order offered the other.
 * An offer with no author came from the designer.
 *
 * @property string $id
 * @property string $order_id
 * @property string|null $author_id
 * @property int $amount
 * @property Carbon|null $deadline
 * @property string|null $message
 * @property OrderOfferState $state
 * @property Carbon $created_at
 */
class OrderOffer extends Model
{
    /** @use HasFactory<OrderOfferFactory> */
    use HasFactory, HasUuids;

    /** Microseconds, so offers sent within the same second keep their order. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'order_id',
        'author_id',
        'amount',
        'deadline',
        'message',
        'state',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'deadline' => 'datetime',
            'state' => OrderOfferState::class,
        ];
    }

    protected function stateValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->state->value);
    }

    /**
     * The offered day as people read it. Dates are stored as midnight where
     * the sender is, so noon of that day is the same date in UTC.
     */
    public function deadlineLabel(): ?string
    {
        return $this->deadline?->copy()->addHours(12)->format('j M Y');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
