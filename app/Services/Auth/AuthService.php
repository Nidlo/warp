<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\DesignerInvitation;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use App\Services\Measurement\MeasurementService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

class AuthService
{
    /**
     * Days a soft-deleted account stays recoverable before the daily purge
     * cron hard-deletes it. Mirrors the `--days=30` flag on
     * `users:purge-soft-deleted` and the user-facing copy in
     * `/data-deletion`.
     */
    public const RECOVERY_WINDOW_DAYS = 30;

    /**
     * Session key holding the user id of an OTP-verified pending restore.
     * Set by VerifyOtp when the phone matches a soft-deleted account,
     * consumed by RestoreAccount / DeclineRestore. Bound to the
     * unauthenticated session so a different device cannot complete the
     * restore on this user's behalf.
     */
    public const PENDING_RESTORE_SESSION_KEY = 'auth.pending_restore_user_id';

    public function __construct(
        private readonly PhoneValidationService $phoneValidation,
        private readonly MeasurementService $measurementService,
    ) {}

    /**
     * Find or create a user by phone number after OTP verification.
     *
     * If the phone matches a soft-deleted account still inside its recovery
     * window, returns `pending_restore` instead of creating a new user; the
     * caller (`VerifyOtp`) stages a session marker and surfaces the restore
     * prompt to the client. Once the recovery window has elapsed the daily
     * purge cron clears the row and a fresh signup goes through the normal
     * `is_new` path.
     *
     * @param  string|null  $invitationToken  Curated-beta invite token consumed
     *                                        on first signup. No-op for existing users; invites are first-tap only.
     *                                        (BE-NIDLO-AUTH-21)
     * @return array{user: User, is_new: bool, claimed: array{orders: int, measurements: int}, pending_restore: bool}
     */
    public function findOrCreateByPhone(string $phone, ?string $invitationToken = null): array
    {
        $phone = PhoneValidationService::normalize($phone);

        $user = User::where('phone', $phone)->first();

        if ($user) {
            $user->update([
                'phone_verified_at' => $user->phone_verified_at ?? now(),
                'is_verified' => true,
                'last_active_at' => now(),
            ]);

            $claimed = $this->linkOrphansByPhone($user);

            return ['user' => $user, 'is_new' => false, 'claimed' => $claimed, 'pending_restore' => false];
        }

        // Phone might belong to a soft-deleted (RTBF'd) account still inside
        // its recovery window. Return the trashed row with `pending_restore`
        // so the resolver can surface the restore prompt to the client
        // instead of creating a parallel account (which the unique
        // constraint on `users.phone` would reject anyway).
        $trashed = User::onlyTrashed()->where('phone', $phone)->first();
        if ($trashed !== null) {
            return ['user' => $trashed, 'is_new' => false, 'claimed' => ['orders' => 0, 'measurements' => 0], 'pending_restore' => true];
        }

        ['user' => $user, 'claimed' => $claimed] = DB::transaction(function () use ($phone, $invitationToken) {
            $newUser = User::create([
                'phone' => $phone,
                'country_code' => $this->phoneValidation->detectCountry($phone),
                'phone_verified_at' => now(),
                'is_verified' => true,
                'last_active_at' => now(),
                'terms_accepted_at' => now(),
                'terms_accepted_version' => config('legal.terms_version'),
                'invitation_token' => $invitationToken,
            ]);

            return ['user' => $newUser, 'claimed' => $this->linkOrphansByPhone($newUser)];
        });

        return ['user' => $user, 'is_new' => true, 'claimed' => $claimed, 'pending_restore' => false];
    }

    /**
     * Email twin of findOrCreateByPhone. Used by the email-OTP sign-in
     * path: the OTP itself proves the caller controls the inbox, so on
     * a successful verify we mint the user (or sign in an existing one)
     * the same way we do for SMS.
     *
     * Email comparisons are case-insensitive so a user who signed up
     * with social-login as "Ama@Example.com" still matches a designer
     * entering "ama@example.com".
     *
     * @param  string|null  $invitationToken  Curated-beta invite token consumed
     *                                        on first signup. No-op for existing users. (BE-NIDLO-AUTH-21)
     * @return array{user: User, is_new: bool, claimed: array{orders: int, measurements: int}, pending_restore: bool}
     */
    public function findOrCreateByEmail(string $email, ?string $invitationToken = null): array
    {
        $email = mb_strtolower(trim($email));

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user) {
            $user->update([
                'email_verified_at' => $user->email_verified_at ?? now(),
                'is_verified' => true,
                'last_active_at' => now(),
            ]);

            // Same orphan-claim sweep as the phone path. linkOrphansByPhone
            // now also runs the email twin internally, so a fresh sign-in
            // picks up orders parked against either handle.
            $claimed = $this->linkOrphansByPhone($user);

            return ['user' => $user, 'is_new' => false, 'claimed' => $claimed, 'pending_restore' => false];
        }

        // Email might belong to a soft-deleted account still inside the
        // 30-day recovery window. Same shape as the phone path so the
        // resolver can surface pendingRestore instead of trying to mint
        // a parallel account (which the unique index would reject).
        $trashed = User::onlyTrashed()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($trashed !== null) {
            return ['user' => $trashed, 'is_new' => false, 'claimed' => ['orders' => 0, 'measurements' => 0], 'pending_restore' => true];
        }

        ['user' => $user, 'claimed' => $claimed] = DB::transaction(function () use ($email, $invitationToken) {
            $newUser = User::create([
                'email' => $email,
                'email_verified_at' => now(),
                'is_verified' => true,
                'last_active_at' => now(),
                'terms_accepted_at' => now(),
                'terms_accepted_version' => config('legal.terms_version'),
                'invitation_token' => $invitationToken,
            ]);

            return ['user' => $newUser, 'claimed' => $this->linkOrphansByPhone($newUser)];
        });

        return ['user' => $user, 'is_new' => true, 'claimed' => $claimed, 'pending_restore' => false];
    }

    /**
     * Find or create a user from a social provider (Google/Apple).
     *
     * @param  string|null  $invitationToken  Curated-beta invite token consumed
     *                                        on first signup. No-op for existing users. (BE-NIDLO-AUTH-21)
     * @return array{user: User, is_new: bool, claimed: array{orders: int, measurements: int}}
     */
    /**
     * Normalise a phone or email the way it is stored, so lookups, OTP
     * delivery and the final write all use the same value.
     */
    public function normalizeContact(string $channel, string $value): string
    {
        return $channel === 'PHONE'
            ? PhoneValidationService::normalize(trim($value))
            : mb_strtolower(trim($value));
    }

    /**
     * Refuse a phone or email that already belongs to someone else. An
     * email another account only typed in (never verified) is not theirs
     * yet, so it does not block the change.
     */
    public function assertContactAvailable(User $user, string $channel, string $value): void
    {
        $taken = User::query()
            ->whereKeyNot($user->id)
            ->when(
                $channel === 'PHONE',
                fn ($q) => $q->where('phone', $value),
                fn ($q) => $q->whereRaw('LOWER(email) = ?', [$value])->whereNotNull('email_verified_at'),
            )
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'value' => [$channel === 'PHONE'
                    ? 'That phone number is already linked to another account.'
                    : 'That email is already linked to another account.'],
            ]);
        }
    }

    /**
     * Store a phone or email the user has just proven they own (the caller
     * verified the one-time code sent to it), then claim any orders and
     * measurements parked against it.
     */
    public function applyVerifiedContact(User $user, string $channel, string $value): User
    {
        return DB::transaction(function () use ($user, $channel, $value): User {
            $this->assertContactAvailable($user, $channel, $value);

            if ($channel === 'PHONE') {
                $user->forceFill(['phone' => $value, 'phone_verified_at' => now()])->save();
            } else {
                $this->releaseUnverifiedEmail($value);
                $user->forceFill(['email' => $value, 'email_verified_at' => now()])->save();
            }

            $this->linkOrphansByPhone($user);

            return $user->refresh();
        });
    }

    /**
     * The provider has just proven ownership of `$email`. Any account that
     * holds the same address without having verified it loses it, so the
     * real owner can sign up; the unverified claim may have been typed by
     * someone else.
     */
    public function releaseUnverifiedEmail(string $email): void
    {
        $holder = User::query()
            ->where('email', $email)
            ->whereNull('email_verified_at')
            ->first();

        if ($holder === null) {
            return;
        }

        $holder->forceFill(['email' => null])->save();
        Log::warning('Released an unverified email claimed by another account', ['user_id' => $holder->id]);
    }

    public function findOrCreateBySocialProvider(
        string $provider,
        string $providerId,
        ?string $email,
        ?string $firstName,
        ?string $lastName,
        ?string $invitationToken = null,
    ): array {
        $providerColumn = match ($provider) {
            'google' => 'google_id',
            'apple' => 'apple_id',
            default => throw new \InvalidArgumentException("Unsupported provider: {$provider}"),
        };

        $user = User::where($providerColumn, $providerId)->first();

        if ($user) {
            $user->update(['last_active_at' => now()]);
            $claimed = $this->linkOrphansByPhone($user);

            return ['user' => $user, 'is_new' => false, 'claimed' => $claimed];
        }

        if ($email) {
            // `$email` is provider-verified (SocialAuthService drops
            // unverified ones). Link only to an account whose own email was
            // verified too: an email typed into a profile without
            // verification must not let a provider sign-in land in that
            // account.
            $user = User::where('email', $email)->whereNotNull('email_verified_at')->first();

            if ($user) {
                $user->update([
                    $providerColumn => $providerId,
                    'email_verified_at' => $user->email_verified_at ?? now(),
                    'is_verified' => true,
                    'last_active_at' => now(),
                ]);
                // The matched user (linked by email) may already have a
                // verified phone from an earlier OTP signup. Claim any
                // orphans for that phone. This closes the gap where a
                // user who signed up via phone, parked orphans, then
                // later signed in via Google with the same email
                // wouldn't see their orphans claimed.
                $claimed = $this->linkOrphansByPhone($user);

                return ['user' => $user, 'is_new' => false, 'claimed' => $claimed];
            }

            // Email might belong to a soft-deleted account from a prior RTBF.
            // Same rationale as the phone guard above.
            $this->guardAgainstSoftDeletedEmail($email);
        }

        $user = DB::transaction(function () use ($email, $firstName, $lastName, $providerColumn, $providerId, $invitationToken): User {
            if ($email) {
                $this->releaseUnverifiedEmail($email);
            }

            return User::create([
                'email' => $email,
                'first_name' => $firstName,
                'last_name' => $lastName,
                $providerColumn => $providerId,
                'email_verified_at' => $email ? now() : null,
                'is_verified' => true,
                'last_active_at' => now(),
                'terms_accepted_at' => now(),
                'terms_accepted_version' => config('legal.terms_version'),
                'invitation_token' => $invitationToken,
            ]);
        });

        // A fresh social-login user has no phone yet, so claimByPhone is a
        // no-op. linkOrphansByPhone handles that gracefully and we keep
        // the call here to stay consistent with the phone path.
        $claimed = $this->linkOrphansByPhone($user);

        return ['user' => $user, 'is_new' => true, 'claimed' => $claimed];
    }

    /**
     * Refuse to create a new user when the phone belongs to a soft-deleted
     * (RTBF'd) account that's still inside its 30-day recovery window. The
     * `users.phone` unique constraint counts soft-deleted rows, so a naive
     * create() would 500 with a Postgres violation; this surfaces the
     * intent in human terms instead.
     *
     * @throws ValidationException
     */
    private function guardAgainstSoftDeletedPhone(string $phone): void
    {
        $exists = User::onlyTrashed()->where('phone', $phone)->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'phone' => 'This account was deleted. Contact support if this is a mistake; recovery is possible within 30 days of the deletion.',
            ]);
        }
    }

    /**
     * Same guard as `guardAgainstSoftDeletedPhone`, for the social-login
     * email path.
     *
     * @throws ValidationException
     */
    private function guardAgainstSoftDeletedEmail(string $email): void
    {
        $exists = User::onlyTrashed()->where('email', $email)->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'email' => 'This account was deleted. Contact support if this is a mistake; recovery is possible within 30 days of the deletion.',
            ]);
        }
    }

    /**
     * Make a user a designer by creating their designer profile (idempotent).
     */
    /**
     * Designer signup is invite-only: a new designer must present an unused,
     * unexpired code. It is consumed in the same transaction that creates
     * the profile, under a row lock, so one code makes exactly one designer.
     */
    public function becomeDesigner(User $user, ?string $inviteCode): User
    {
        if ($user->isDesigner()) {
            return $user;
        }

        DB::transaction(function () use ($user, $inviteCode): void {
            $invitation = $inviteCode === null || trim($inviteCode) === ''
                ? null
                : DesignerInvitation::query()
                    ->where('code_hash', DesignerInvitation::hashCode($inviteCode))
                    ->lockForUpdate()
                    ->first();

            if ($invitation === null || ! $invitation->isUsable()) {
                throw ValidationException::withMessages([
                    'inviteCode' => ['That invite code isn\'t valid or has already been used.'],
                ]);
            }

            $invitation->update(['used_by' => $user->id, 'used_at' => now()]);

            $this->createDesignerProfile($user);
        });

        return $user->refresh();
    }

    private function createDesignerProfile(User $user): void
    {
        $user->designerProfile()->create([
            'is_accepting_orders' => true,
            'rating_avg' => 0,
            'total_reviews' => 0,
            'orders_completed' => 0,
            'on_time_rate' => 0,
            'profile_completeness' => 0,
        ]);

        $user->refresh();
        /** @var DesignerProfile $profile */
        $profile = $user->designerProfile;
        // Spatie sets the slug on create, but guarantee it here too so a
        // factory / seeder / future create path can never leave a designer
        // unreachable at /designer/{slug}. No-op when already set.
        $profile->ensureSlug();
        $profile->recalculateCompleteness();
    }

    /**
     * Mark the user as onboarded (idempotent).
     *
     * Also re-stamps the current terms version. The frontend gates this
     * mutation behind a T&C checkbox on the final onboarding step, so the
     * call itself is the user's explicit acceptance of the live version
     * (which may have changed between signup and onboarding completion).
     */
    public function completeOnboarding(User $user): User
    {
        $fields = [
            'terms_accepted_at' => now(),
            'terms_accepted_version' => config('legal.terms_version'),
        ];

        if ($user->onboarded_at === null) {
            $fields['onboarded_at'] = now();
        }

        $user->update($fields);

        return $user->refresh();
    }

    /**
     * Start a Sanctum session for the user (cookie-based SPA auth).
     * Also issues a token for backward compatibility during transition.
     *
     * @return string|null The plaintext token (null if session-only).
     */
    public function loginSession(User $user): ?string
    {
        // Use the `web` guard explicitly. The bare `Auth::login` call goes
        // through the AuthManager's default guard, which Lighthouse's
        // AttemptAuthentication middleware swaps to `sanctum` for the
        // duration of the GraphQL request (config/lighthouse.php:guards).
        // The sanctum guard is a RequestGuard and has no login() method:
        // calling it throws BadMethodCallException and surfaces to the FE
        // as "Internal server error" on verifyOtp / socialLogin.
        Auth::guard('web')->login($user);
        Session::regenerate();

        // Also issue a token for backward compatibility with clients
        // still using Bearer auth during the transition period.
        return $user->createToken('session')->plainTextToken;
    }

    /**
     * Issue a Sanctum token for the user.
     *
     * @deprecated Use loginSession() for SPA auth. Kept for backward compat.
     */
    public function issueToken(User $user, string $deviceName = 'default'): string
    {
        return $user->createToken($deviceName)->plainTextToken;
    }

    /**
     * Revoke all tokens and invalidate the session (logout from all devices).
     */
    public function revokeAllTokens(User $user): void
    {
        $user->tokens()->delete();

        // Invalidate the current session
        Session::invalidate();
        Session::regenerateToken();
    }

    /**
     * Sign the user out of every device. Revokes all Sanctum personal access
     * tokens AND deletes every session row owned by the user, so cookie-based
     * SPA sessions on other devices invalidate at their next request.
     *
     * Returns the number of sessions deleted (excludes the current one, which
     * is also wiped; the count is purely informational).
     */
    public function signOutAllDevices(User $user): int
    {
        $user->tokens()->delete();

        // The `database` session driver stores rows keyed by `user_id`.
        // Deleting them invalidates every browser session this user holds,
        // including the current one, which then re-asserts via
        // `EnsureFrontendRequestsAreStateful` and gets bounced to /auth/phone
        // on the next request.
        $sessionsDeleted = DB::table('sessions')
            ->where('user_id', $user->id)
            ->delete();

        Session::invalidate();
        Session::regenerateToken();

        return $sessionsDeleted;
    }

    /**
     * Soft-delete the given user. Revokes every Sanctum token, wipes every
     * session row owned by the user, and stamps `deleted_at`. The daily
     * `users:purge-soft-deleted` cron force-deletes the row (and runs the
     * cascade job) once it has been trashed for longer than
     * `RECOVERY_WINDOW_DAYS`. Until then the user can restore via the
     * `restoreAccount` mutation.
     */
    public function softDeleteUser(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();

            DB::table('sessions')
                ->where('user_id', $user->id)
                ->delete();

            $user->delete();
        });

        Session::invalidate();
        Session::regenerateToken();

        Log::info('User soft-deleted (RTBF recovery window started)', [
            'user_id' => $user->id,
            'recovery_window_days' => self::RECOVERY_WINDOW_DAYS,
        ]);
    }

    /**
     * Force-delete the given user immediately. Dispatches the cascade job
     * first so the same Fitscan + media cleanup the daily cron does still
     * fires, then hard-deletes the row. Used by `deleteMyAccount(immediate: true)`
     * when the caller opts out of the recovery window.
     */
    public function forceDeleteUser(User $user): void
    {
        $userId = $user->id;

        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $userId)->delete();

        \App\Jobs\PurgeUserCascadeJob::dispatch($userId);
        $user->forceDelete();

        Session::invalidate();
        Session::regenerateToken();

        Log::info('User force-deleted (immediate, no recovery window)', [
            'user_id' => $userId,
        ]);
    }

    /**
     * Restore a soft-deleted user, log them in, and return the same shape
     * `findOrCreateByPhone` does. Throws ValidationException if the row is
     * not actually trashed or has aged past the recovery window. In those
     * cases the resolver should treat the request as "your account is gone".
     *
     * @return array{user: User, is_new: bool, claimed: array{orders: int, measurements: int}, pending_restore: bool}
     *
     * @throws ValidationException
     */
    public function restoreSoftDeletedUser(string $userId): array
    {
        $user = User::onlyTrashed()->find($userId);

        if ($user === null) {
            throw ValidationException::withMessages([
                'account' => 'We could not find a recoverable account for this number. The 30-day window may have already closed.',
            ]);
        }

        $window = self::RECOVERY_WINDOW_DAYS;
        if ($user->deleted_at?->lt(now()->subDays($window))) {
            throw ValidationException::withMessages([
                'account' => "The {$window}-day recovery window has closed. Please sign up for a fresh account.",
            ]);
        }

        $user->restore();
        $user->update(['last_active_at' => now()]);

        $claimed = $this->linkOrphansByPhone($user);

        Log::info('Soft-deleted account restored', [
            'user_id' => $user->id,
            'days_since_delete' => $user->deleted_at?->diffInDays(now()),
        ]);

        return ['user' => $user, 'is_new' => false, 'claimed' => $claimed, 'pending_restore' => false];
    }

    /**
     * Link any unlinked internal orders that match this user's phone number.
     */
    public function linkOrdersByPhone(User $user): int
    {
        // Only a verified phone proves the orders are this person's: an
        // unverified number could have been typed in to claim someone else's.
        if (! $user->phone || $user->phone_verified_at === null) {
            return 0;
        }

        $count = Order::whereNull('client_id')
            ->where('client_phone', $user->phone)
            ->update(['client_id' => $user->id]);

        if ($count > 0) {
            Log::info('Linked internal orders to user on signup', [
                'user_id' => $user->id,
                'phone' => substr($user->phone, 0, -4).'****',
                'orders_linked' => $count,
            ]);
        }

        return $count;
    }

    /**
     * Email twin of linkOrdersByPhone: claim any unlinked orders that a
     * designer parked against this user's email. Comparison is forced to
     * lowercase so a designer who typed "Ama@Example.com" still hits a
     * user who signed up as "ama@example.com" (Postgres is otherwise
     * case-sensitive on equality).
     */
    public function linkOrdersByEmail(User $user): int
    {
        if (! $user->email || $user->email_verified_at === null) {
            return 0;
        }

        $lower = mb_strtolower($user->email);

        $count = Order::whereNull('client_id')
            ->whereRaw('LOWER(client_email) = ?', [$lower])
            ->update(['client_id' => $user->id]);

        if ($count > 0) {
            Log::info('Linked internal orders to user on signup (by email)', [
                'user_id' => $user->id,
                'email_domain' => substr(strrchr($user->email, '@') ?: '', 0),
                'orders_linked' => $count,
            ]);
        }

        return $count;
    }

    /**
     * Claim every orphan record (orders + measurements) keyed to this
     * user's contact handles, in a single transaction so a failure
     * mid-claim doesn't leave the user with half their walk-in history.
     * Safe to call on any code path that produces a freshly-authenticated
     * user; no-ops gracefully when a handle isn't on record (e.g. social
     * login with no confirmed phone, or phone-OTP signup with no email).
     *
     * Note on naming: the method is still called *byPhone* for back-compat
     * with every existing call site, but it now also runs the email
     * sweep. Both have to fire on every signup or an email-only walk-in
     * would never claim.
     *
     * @return array{orders: int, measurements: int}
     */
    public function linkOrphansByPhone(User $user): array
    {
        if (! $user->phone && ! $user->email) {
            return ['orders' => 0, 'measurements' => 0];
        }

        return DB::transaction(function () use ($user): array {
            return [
                'orders' => $this->linkOrdersByPhone($user) + $this->linkOrdersByEmail($user),
                'measurements' => $this->measurementService->claimByPhone($user),
            ];
        });
    }
}
