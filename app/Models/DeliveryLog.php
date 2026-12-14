<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DeliveryStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The outcome of one notification on one channel. Holds no message text
 * and no recipient address.
 *
 * @property string $id
 * @property string|null $notification_id
 * @property string $user_id
 * @property string $channel
 * @property string $category
 * @property string|null $provider_message_id
 * @property DeliveryStatus $status
 * @property int $cost_estimate_minor
 * @property string|null $error_code
 */
class DeliveryLog extends Model
{
    /** @use HasFactory<\Database\Factories\DeliveryLogFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'notification_id',
        'user_id',
        'channel',
        'category',
        'provider_message_id',
        'status',
        'cost_estimate_minor',
        'error_code',
    ];

    protected function casts(): array
    {
        return [
            'status' => DeliveryStatus::class,
            'cost_estimate_minor' => 'integer',
        ];
    }

    /**
     * Moves the status forward and saves. A provider report that arrives
     * late or twice never moves it back, and a failed send stays failed.
     */
    public function advanceTo(DeliveryStatus $status, ?string $errorCode = null): bool
    {
        if ($this->status === DeliveryStatus::Failed || $status->rank() <= $this->status->rank()) {
            return false;
        }

        $this->status = $status;
        if ($status === DeliveryStatus::Failed) {
            $this->error_code = $errorCode;
        }

        return $this->save();
    }

    /** @return BelongsTo<Notification, $this> */
    public function notification(): BelongsTo
    {
        return $this->belongsTo(Notification::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
