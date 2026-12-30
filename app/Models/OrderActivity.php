<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderActivityKind;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One edit to an order, or a call logged against it. Append only.
 *
 * @property string $id
 * @property string $order_id
 * @property string|null $actor_id
 * @property OrderActivityKind $kind
 * @property string|null $subject
 * @property mixed $before
 * @property mixed $after
 * @property string|null $note
 * @property Carbon $created_at
 */
class OrderActivity extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /** Microseconds, so a call logged right after an edit still sorts after it. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'order_id',
        'actor_id',
        'kind',
        'subject',
        'before',
        'after',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'kind' => OrderActivityKind::class,
            'before' => 'json',
            'after' => 'json',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
