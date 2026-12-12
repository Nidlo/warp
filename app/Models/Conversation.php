<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Conversation extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'designer_id',
        'client_id',
        'last_message_at',
    ];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
        ];
    }

    // ── Relationships ──────────────────────────────────────────

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        // Plain relation - resolvers / services apply their own ordering.
        // The previous DESC default was surprising for callers that wanted
        // chronological iteration (e.g. exports, replays). The dedicated
        // `latestMessage()` HasOne below covers the "most recent" case.
        // (BE-NIDLO-MSG-06 / BE-M20)
        return $this->hasMany(Message::class);
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(Message::class)->where('is_hidden', false)->orderByDesc('created_at');
    }

    // ── Scopes ─────────────────────────────────────────────────

    public function scopeForUser(Builder $query, string $userId): Builder
    {
        return $query->where(function (Builder $q) use ($userId) {
            $q->where('designer_id', $userId)
                ->orWhere('client_id', $userId);
        });
    }

    // ── Helpers ────────────────────────────────────────────────

    public function isParticipant(User $user): bool
    {
        return $this->designer_id === $user->id || $this->client_id === $user->id;
    }

    public function otherParticipant(User $user): BelongsTo
    {
        return $this->designer_id === $user->id
            ? $this->client()
            : $this->designer();
    }

    public function recipientId(string $senderId): string
    {
        return $this->designer_id === $senderId
            ? $this->client_id
            : $this->designer_id;
    }
}
