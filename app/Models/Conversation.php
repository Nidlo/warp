<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ConversationKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property ConversationKind $kind
 * @property string|null $client_id
 * @property-read string $kind_value
 */
class Conversation extends Model
{
    use HasFactory, HasUuids;

    /** @var array<string, string> */
    protected $attributes = [
        'kind' => 'client',
    ];

    protected $fillable = [
        'order_id',
        'kind',
        'designer_id',
        'client_id',
        'last_message_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ConversationKind::class,
            'last_message_at' => 'datetime',
        ];
    }

    protected function kindValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->kind->value);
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

    /** Client threads the user is a party to, and team threads of orders they work on. */
    public function scopeForUser(Builder $query, string $userId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $client) => $client
                ->where('kind', ConversationKind::Client->value)
                ->where(fn (Builder $party) => $party->where('designer_id', $userId)->orWhere('client_id', $userId)))
            ->orWhere(fn (Builder $team) => $team
                ->where('kind', ConversationKind::Team->value)
                ->whereIn('order_id', Order::query()->teamOf($userId)->select('id'))));
    }

    // ── Helpers ────────────────────────────────────────────────

    public function isTeam(): bool
    {
        return $this->kind === ConversationKind::Team;
    }

    /** Team membership is checked live, so someone who left the team is out at once. */
    public function isParticipant(User $user): bool
    {
        if ($this->isTeam()) {
            return Order::query()->whereKey($this->order_id)->teamOf($user->id)->exists();
        }

        return $this->designer_id === $user->id || $this->client_id === $user->id;
    }

    public function otherParticipant(User $user): BelongsTo
    {
        return $this->designer_id === $user->id
            ? $this->client()
            : $this->designer();
    }

    /**
     * Who gets a message the sender posts here.
     *
     * @return list<string>
     */
    public function recipientIds(string $senderId): array
    {
        if ($this->isTeam()) {
            $order = Order::query()->findOrFail($this->order_id);

            return array_values(array_filter($order->teamMemberIds(), fn (string $id) => $id !== $senderId));
        }

        $recipient = $this->designer_id === $senderId ? $this->client_id : $this->designer_id;

        return $recipient === null ? [] : [(string) $recipient];
    }
}
