<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EnvelopeEncrypted;
use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One persisted outbound SMS / email. The body (and any OTP code inside
 * it) is encrypted at rest under the 'messaging' scope and only decrypts
 * when read through the model, which the admin surface gates behind a
 * super-admin role.
 *
 * @property string $id
 * @property MessageChannel $channel
 * @property string $category
 * @property string|null $provider
 * @property string $recipient
 * @property string|null $sender_id
 * @property string|null $subject
 * @property string $body
 * @property MessageStatus $status
 * @property string|null $provider_message_id
 * @property string|null $error
 * @property int $attempts
 * @property string|null $user_id
 * @property array<string, mixed>|null $meta
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $last_attempt_at
 */
class OutboundMessage extends Model
{
    use HasUuids;

    /** @var array<string, mixed> */
    protected $attributes = [
        'attempts' => 1,
    ];

    protected $fillable = [
        'channel',
        'category',
        'provider',
        'recipient',
        'sender_id',
        'subject',
        'body',
        'status',
        'provider_message_id',
        'error',
        'attempts',
        'user_id',
        'meta',
        'sent_at',
        'last_attempt_at',
    ];

    protected function casts(): array
    {
        return [
            'channel' => MessageChannel::class,
            'status' => MessageStatus::class,
            'body' => EnvelopeEncrypted::class.':messaging',
            'meta' => 'array',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
            'last_attempt_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
