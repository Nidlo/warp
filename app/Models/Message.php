<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EnvelopeEncrypted;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'conversation_id',
        'sender_id',
        'body',
        'media_url',
        'media_type',
        'read_at',
        'is_hidden',
        'hidden_at',
        'hidden_by',
    ];

    protected function casts(): array
    {
        return [
            // Envelope-encrypted at rest under the 'messages' DEK.
            // Plaintext is still server-readable through the cast
            // (so Reverb broadcasts, FCM push previews, and admin
            // dispute viewing keep working). True E2EE is Option D
            // in docs/security/encryption.md.
            'body' => EnvelopeEncrypted::class.':messages',
            'read_at' => 'datetime',
            'is_hidden' => 'boolean',
            'hidden_at' => 'datetime',
        ];
    }

    // ── Relationships ──────────────────────────────────────────

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    // ── Scopes ─────────────────────────────────────────────────

    /**
     * Messages a moderator has not hidden. Hidden messages stay on record
     * for the admin panel but are never shown or counted for participants.
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_hidden', false);
    }

    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }

    public function scopeForRecipient(Builder $query, string $userId): Builder
    {
        return $query->where('sender_id', '!=', $userId);
    }
}
