<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasInviteToken;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An invitation for a designer from outside to work on one order. The
 * plain token is shown to the inviter once, in the link, and never stored.
 *
 * @property string $id
 * @property string $order_id
 * @property string|null $invited_by
 * @property string $contact
 * @property string|null $invitee_id
 * @property string $instructions
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property string|null $used_by
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 */
class OrderInvitation extends Model
{
    use HasInviteToken;
    use HasUuids;

    protected $fillable = [
        'order_id',
        'invited_by',
        'contact',
        'invitee_id',
        'instructions',
        'token_hash',
        'expires_at',
        'used_at',
        'used_by',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<OrderInvitation>  $query
     * @return Builder<OrderInvitation>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
