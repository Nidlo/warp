<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EnvelopeEncrypted;
use App\Enums\NotificationType;
use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Traits\HasWallet;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Lab404\Impersonate\Models\Impersonate;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, HasName, Wallet
{
    use HasApiTokens, HasFactory, HasRoles, HasUuids, HasWallet, Impersonate, Notifiable, SoftDeletes;

    protected $fillable = [
        'phone',
        'email',
        'first_name',
        'last_name',
        'other_names',
        'height_cm',
        'password',
        'avatar_url',
        'avatar_public_id',
        'avatar_file_hash',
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
        'invitation_token',
        'phone_verified_at',
        'email_verified_at',
        'onboarded_at',
        'last_active_at',
        'deactivated_at',
        'deactivated_until',
        'warning_count',
        'terms_accepted_at',
        'terms_accepted_version',
        'fcm_token',
        'notification_preferences',
        'quiet_hours_start',
        'quiet_hours_end',
        'style_profile',
        'style_profile_generated_at',
        'tour_progress',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'admin_email_otp_enabled',
        'admin_sms_otp_enabled',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'google_id',
        'apple_id',
        'fcm_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'is_verified' => 'boolean',
            'height_cm' => 'integer',
            'location_lat' => 'decimal:8',
            'location_lng' => 'decimal:8',
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'onboarded_at' => 'datetime',
            'last_active_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'deactivated_until' => 'datetime',
            'warning_count' => 'integer',
            'terms_accepted_at' => 'datetime',
            'password' => 'hashed',
            'notification_preferences' => 'array',
            'style_profile' => 'array',
            'style_profile_generated_at' => 'datetime',
            'tour_progress' => 'array',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            // Lookup PII (D-01). Hash-and-encrypt pattern: the
            // matching phone_hash / email_hash columns are
            // auto-populated by the boot() hook below from the
            // plaintext on every save, so WHERE phone = ? still
            // works via User::lookupByPhone($e164).
            'phone' => EnvelopeEncrypted::class.':users_lookup',
            'email' => EnvelopeEncrypted::class.':users_lookup',
            // Address PII (D-01). Encrypted under the 'users_pii' DEK.
            'address_line' => EnvelopeEncrypted::class.':users_pii',
            'postal_code' => EnvelopeEncrypted::class.':users_pii',
            'two_factor_confirmed_at' => 'datetime',
            'admin_email_otp_enabled' => 'boolean',
            'admin_sms_otp_enabled' => 'boolean',
        ];
    }

    /**
     * Keep phone_hash / email_hash in sync with the (encrypted)
     * phone / email columns on every save. The hash columns are the
     * only thing WHERE clauses can match against now that the
     * plaintext is non-deterministically ciphertext, so missing this
     * hook would silently break login + signup dedupe.
     *
     * Recomputes when isDirty('phone'|'email') flips - and on initial
     * insert when isDirty returns true for any non-null column.
     */
    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            $lookup = app(\App\Services\Security\PiiLookupService::class);

            if ($user->isDirty('phone')) {
                $user->phone_hash = $user->phone !== null && $user->phone !== ''
                    ? $lookup->forPhone((string) $user->phone)
                    : null;
            }
            if ($user->isDirty('email')) {
                $user->email_hash = $user->email !== null && $user->email !== ''
                    ? $lookup->forEmail(mb_strtolower(trim((string) $user->email)))
                    : null;
            }
        });
    }

    /**
     * Exact-match lookup by phone. Caller normalises to E.164 before
     * calling; PiiLookupService will throw if the value is not E.164.
     *
     * @return \Illuminate\Database\Eloquent\Builder<self>
     */
    public static function lookupByPhone(string $e164): \Illuminate\Database\Eloquent\Builder
    {
        $hash = app(\App\Services\Security\PiiLookupService::class)->forPhone($e164);

        return static::query()->where('phone_hash', $hash);
    }

    /**
     * Exact-match lookup by email. Caller may pass any case; this
     * helper normalises before hashing so the caller does not have
     * to know about the case rule.
     *
     * @return \Illuminate\Database\Eloquent\Builder<self>
     */
    public static function lookupByEmail(string $email): \Illuminate\Database\Eloquent\Builder
    {
        $normalised = mb_strtolower(trim($email));
        $hash = app(\App\Services\Security\PiiLookupService::class)->forEmail($normalised);

        return static::query()->where('email_hash', $hash);
    }

    /**
     * QA-AD-AUTH-004 (rev): Returns the admin's enabled second-factor
     * methods in priority order (TOTP > Email > SMS). Each method has
     * its own gate:
     *   - TOTP requires a confirmed enrolment
     *   - Email OTP requires a verified email address
     *   - SMS OTP requires a verified phone number
     * Returns an empty array when none are on; the login flow then
     * skips the second-factor prompt and a soft banner nudges the user
     * to add one.
     *
     * @return list<\App\Enums\AdminVerificationMethod>
     */
    public function enabledAdminVerificationMethods(): array
    {
        $methods = [];
        if ($this->hasTwoFactorEnabled()) {
            $methods[] = \App\Enums\AdminVerificationMethod::Totp;
        }
        if ($this->admin_email_otp_enabled && $this->email_verified_at !== null) {
            $methods[] = \App\Enums\AdminVerificationMethod::Email;
        }
        if ($this->admin_sms_otp_enabled && $this->phone_verified_at !== null) {
            $methods[] = \App\Enums\AdminVerificationMethod::Sms;
        }

        return $methods;
    }

    public function hasAnyAdminSecondFactor(): bool
    {
        return $this->enabledAdminVerificationMethods() !== [];
    }

    /**
     * QA-AD-AUTH-004: true only after the user has verified a TOTP code at
     * enrollment. A user with a secret but no `two_factor_confirmed_at` is
     * mid-enrollment and should be treated as NOT having 2FA.
     */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /**
     * QA-AD-USER-012: Only super-admin can launch an impersonation session.
     * Other admin roles see no Impersonate action; the trait default
     * (`return true`) is too permissive for our threat model.
     */
    public function canImpersonate(): bool
    {
        return $this->hasRole('super-admin');
    }

    /**
     * QA-AD-USER-012: Block impersonation of any admin (no horizontal
     * super-admin → finance) and any deactivated user (no log-in by proxy).
     * The controller layer also blocks self-impersonation.
     */
    public function canBeImpersonated(): bool
    {
        if ($this->deactivated_at !== null) {
            return false;
        }

        return ! $this->hasAnyRole(['super-admin', 'support', 'finance', 'moderator']);
    }

    /**
     * Get the user's full name. Composes first + other_names + last in the
     * Ghanaian convention where `other_names` slots between given and family
     * names. Trims each part so stray whitespace from form input doesn't
     * propagate into greetings / receipts / push titles. Returns `null` only
     * when every name part is empty after trimming. (BE-NIDLO-PROFILE-06 / BE-M17)
     */
    protected function fullName(): Attribute
    {
        return Attribute::get(function (): ?string {
            $parts = array_filter(array_map(
                fn (?string $part) => $part === null ? '' : trim($part),
                [$this->first_name, $this->other_names, $this->last_name],
            ), fn (string $part) => $part !== '');

            return $parts === [] ? null : implode(' ', $parts);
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

    public function canAccessPanel(Panel $panel): bool
    {
        // Suspended admins (deactivated_at IS NOT NULL) lose panel access at
        // the boundary, even if their roles still attach. Prevents a
        // suspended super-admin from opening the panel during incident review.
        if ($this->deactivated_at !== null) {
            return false;
        }

        return $this->hasRole(['super-admin', 'support', 'finance', 'moderator']);
    }

    public function getFilamentName(): string
    {
        return $this->full_name ?? $this->email ?? $this->phone ?? (string) $this->id;
    }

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
