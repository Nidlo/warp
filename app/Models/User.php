<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\NotificationType;
use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Traits\HasWallet;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements Wallet
{
    use HasApiTokens, HasFactory, HasUuids, HasWallet, Notifiable, SoftDeletes;

    protected $fillable = [
        'phone',
        'email',
        'first_name',
        'last_name',
        'other_names',
        'password',
        'avatar_url',
        'avatar_public_id',
        'city',
        'address_line',
        'region',
        'postal_code',
        'formatted_address',
        'country_code',
        'location_lat',
        'location_lng',
        'google_id',
        'apple_id',
        'is_verified',
        'trust_level',
        'referral_source',
        'referral_code',
        'phone_verified_at',
        'email_verified_at',
        'onboarded_at',
        'last_active_at',
        'deactivated_at',
        'terms_accepted_at',
        'fcm_token',
        'notification_preferences',
        'quiet_hours_start',
        'quiet_hours_end',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'google_id',
        'apple_id',
        'fcm_token',
    ];

    protected function casts(): array
    {
        return [
            'is_verified' => 'boolean',
            'location_lat' => 'decimal:8',
            'location_lng' => 'decimal:8',
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'onboarded_at' => 'datetime',
            'last_active_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'password' => 'hashed',
            'notification_preferences' => 'array',
        ];
    }

    /**
     * Get the user's full name (first + other + last).
     */
    protected function fullName(): Attribute
    {
        return Attribute::get(function (): ?string {
            $parts = array_filter([
                $this->first_name,
                $this->other_names,
                $this->last_name,
            ]);

            return count($parts) > 0 ? implode(' ', $parts) : null;
        });
    }

    /**
     * Whether the user has completed onboarding.
     */
    protected function isOnboarded(): Attribute
    {
        return Attribute::get(fn (): bool => $this->onboarded_at !== null);
    }

    // ── Relationships ──────────────────────────────────────────

    public function designerProfile(): HasOne
    {
        return $this->hasOne(DesignerProfile::class);
    }

    public function clientProfile(): HasOne
    {
        return $this->hasOne(ClientProfile::class);
    }

    public function measurements(): HasMany
    {
        return $this->hasMany(Measurement::class);
    }

    public function defaultMeasurement(): HasOne
    {
        return $this->hasOne(Measurement::class)->where('is_default', true);
    }

    public function clientOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'client_id');
    }

    public function designerOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'designer_id');
    }

    public function ownedOrganizations(): HasMany
    {
        return $this->hasMany(Organization::class, 'owner_id');
    }

    public function designerConversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'designer_id');
    }

    public function clientConversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'client_id');
    }

    public function sentMessages(): HasMany
    {
        return $this->hasMany(Message::class, 'sender_id');
    }

    public function verificationDocuments(): HasMany
    {
        return $this->hasMany(VerificationDocument::class);
    }

    // ── Helpers ────────────────────────────────────────────────

    public function isDesigner(): bool
    {
        return $this->designerProfile !== null;
    }

    public function isClient(): bool
    {
        return true; // Every user can browse and order
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'payer_id');
    }

    public function reviewsGiven(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewer_id');
    }

    public function reviewsReceived(): HasMany
    {
        return $this->hasMany(Review::class, 'designer_id');
    }

    // ── Wallet Accounts (MoMo payout destinations) ───────────

    public function walletAccounts(): HasMany
    {
        return $this->hasMany(WalletAccount::class);
    }

    public function primaryWalletAccount(): HasOne
    {
        return $this->hasOne(WalletAccount::class)
            ->where('is_primary', true)
            ->where('is_verified', true);
    }

    public function hasVerifiedWalletAccount(): bool
    {
        return $this->walletAccounts()->where('is_verified', true)->exists();
    }

    // ── Notifications ──────────────────────────────────────────

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    public function unreadNotificationsCount(): int
    {
        return $this->notifications()->whereNull('read_at')->count();
    }

    public function isInQuietHours(): bool
    {
        if ($this->quiet_hours_start === null || $this->quiet_hours_end === null) {
            return false;
        }

        $now = now()->format('H:i');
        $start = $this->quiet_hours_start;
        $end = $this->quiet_hours_end;

        // Handle overnight window (e.g., 22:00 → 07:00)
        if ($start > $end) {
            return $now >= $start || $now < $end;
        }

        return $now >= $start && $now < $end;
    }

    public function wantsChannel(NotificationType $type, string $channel): bool
    {
        $prefs = $this->notification_preferences ?? [];
        $typeKey = $type->value;

        if (isset($prefs[$typeKey][$channel])) {
            return (bool) $prefs[$typeKey][$channel];
        }

        // Fall back to type defaults
        return in_array($channel, $type->defaultChannels(), true);
    }
}
