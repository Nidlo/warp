<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A member given an atelier order to work on, the whole order or one stage of it. Released rows stay as the
 * order's assignment history; a row handed off from another links back to it.
 *
 * @property string $id
 * @property string $order_id
 * @property string $user_id
 * @property string|null $assigned_by
 * @property string $instructions
 * @property string|null $step_id
 * @property OrderStatus|null $stage
 * @property string|null $handed_from_id
 * @property Carbon|null $released_at
 * @property Carbon $created_at
 */
class OrderAssignment extends Model
{
    use HasUuids;

    protected $fillable = [
        'order_id',
        'user_id',
        'assigned_by',
        'instructions',
        'step_id',
        'stage',
        'handed_from_id',
        'released_at',
    ];

    protected function casts(): array
    {
        return [
            'released_at' => 'datetime',
            'stage' => OrderStatus::class,
        ];
    }

    /**
     * @param  Builder<OrderAssignment>  $query
     * @return Builder<OrderAssignment>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('released_at');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /** @return BelongsTo<OrderStep, $this> */
    public function step(): BelongsTo
    {
        return $this->belongsTo(OrderStep::class);
    }

    /** @return BelongsTo<OrderAssignment, $this> */
    public function handedFrom(): BelongsTo
    {
        return $this->belongsTo(OrderAssignment::class, 'handed_from_id');
    }
}
