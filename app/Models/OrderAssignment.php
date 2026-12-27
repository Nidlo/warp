<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A member given an atelier order to work on. Released rows stay as the order's assignment history.
 *
 * @property string $id
 * @property string $order_id
 * @property string $user_id
 * @property string|null $assigned_by
 * @property string $instructions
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
        'released_at',
    ];

    protected function casts(): array
    {
        return [
            'released_at' => 'datetime',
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
}
