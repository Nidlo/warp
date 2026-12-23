<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EnvelopeEncrypted;
use App\Enums\ContactChannelType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A chat app connected to a user: the chat id (Telegram), the number
 * (WhatsApp) or the page-scoped id (Messenger, Instagram) Nidlo sends to.
 *
 * @property string $id
 * @property string $user_id
 * @property ContactChannelType $channel
 * @property string $identifier
 * @property Carbon|null $verified_at
 * @property bool $is_primary
 * @property Carbon|null $last_inbound_at
 * @property Carbon|null $stopped_at
 * @property array<string, mixed>|null $metadata
 * @property string|null $consent_source
 */
class ContactChannel extends Model
{
    /** @use HasFactory<\Database\Factories\ContactChannelFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'user_id',
        'channel',
        'identifier',
        'verified_at',
        'is_primary',
        'last_inbound_at',
        'stopped_at',
        'metadata',
        'consent_source',
    ];

    protected $hidden = ['identifier', 'metadata'];

    protected function casts(): array
    {
        return [
            'channel' => ContactChannelType::class,
            'verified_at' => 'datetime',
            'is_primary' => 'boolean',
            'last_inbound_at' => 'datetime',
            'stopped_at' => 'datetime',
            'metadata' => EnvelopeEncrypted::class.':messaging,array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Verified and not switched off by the user (/stop, STOP, blocked bot).
     *
     * @param  Builder<ContactChannel>  $query
     * @return Builder<ContactChannel>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNotNull('verified_at')->whereNull('stopped_at');
    }

    /**
     * A handle safe to show back to the user: never the raw chat id or the
     * full number.
     */
    public function displayHandle(): string
    {
        if ($this->channel === ContactChannelType::Whatsapp) {
            return substr($this->identifier, 0, 4).' ** *** '.substr($this->identifier, -2);
        }

        $username = $this->metadata['username'] ?? null;

        return is_string($username) && $username !== ''
            ? '@'.substr($username, 0, 2).str_repeat('*', max(1, strlen($username) - 2))
            : $this->channel->label().' account';
    }
}
