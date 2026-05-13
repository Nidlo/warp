<?php

declare(strict_types=1);

namespace App\Services\Auth;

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
    public function __construct(
        private readonly PhoneValidationService $phoneValidation,
        private readonly MeasurementService $measurementService,
    ) {}

    /**
     * Find or create a user by phone number after OTP verification.
     *
     * @param  string|null  $invitationToken  Curated-beta invite token consumed
     *                                        on first signup. No-op for existing users — invites are first-tap only.
     *                                        (BE-NIDLO-AUTH-21)
     * @return array{user: User, is_new: bool}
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

            $this->linkOrphansByPhone($user);

            return ['user' => $user, 'is_new' => false];
        }

        // Phone might belong to a soft-deleted (RTBF'd) account. The DB
        // unique constraint includes trashed rows, so a naive create() would
        // 500. Surface a friendly error instead. After the 30-day recovery
        // window the daily purge cron clears the row and the slot frees up.
        $this->guardAgainstSoftDeletedPhone($phone);

        $user = DB::transaction(function () use ($phone, $invitationToken) {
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

            $this->linkOrphansByPhone($newUser);

            return $newUser;
        });

        return ['user' => $user, 'is_new' => true];
    }

    /**
     * Find or create a user from a social provider (Google/Apple).
     *
     * @param  string|null  $invitationToken  Curated-beta invite token consumed
     *                                        on first signup. No-op for existing users. (BE-NIDLO-AUTH-21)
     * @return array{user: User, is_new: bool}
     */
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
            $this->linkOrphansByPhone($user);

            return ['user' => $user, 'is_new' => false];
        }

        if ($email) {
            $user = User::where('email', $email)->first();

            if ($user) {
                $user->update([
                    $providerColumn => $providerId,
                    'email_verified_at' => $user->email_verified_at ?? now(),
                    'is_verified' => true,
                    'last_active_at' => now(),
                ]);
                // The matched user (linked by email) may already have a
                // verified phone from an earlier OTP signup. Claim any
                // orphans for that phone — closes the gap where a user
                // who signed up via phone, parked orphans, then later
                // signed in via Google with the same email wouldn't see
                // their orphans claimed.
                $this->linkOrphansByPhone($user);

                return ['user' => $user, 'is_new' => false];
            }

            // Email might belong to a soft-deleted account from a prior RTBF.
            // Same rationale as the phone guard above.
            $this->guardAgainstSoftDeletedEmail($email);
        }

        $user = DB::transaction(fn () => User::create([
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
        ]));

        // A fresh social-login user has no phone yet, so claimByPhone is a
        // no-op — but linkOrphansByPhone handles that gracefully and we
        // keep the call here to stay consistent with the phone path.
        $this->linkOrphansByPhone($user);

        return ['user' => $user, 'is_new' => true];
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
                'phone' => 'This account was deleted. Contact support if this is a mistake — recovery is possible within 30 days of the deletion.',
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
                'email' => 'This account was deleted. Contact support if this is a mistake — recovery is possible within 30 days of the deletion.',
            ]);
        }
    }

    /**
     * Make a user a designer by creating their designer profile (idempotent).
     */
    public function becomeDesigner(User $user): User
    {
        if ($user->isDesigner()) {
            return $user;
        }

        $user->designerProfile()->create([
            'is_accepting_orders' => true,
            'rating_avg' => 0,
            'total_reviews' => 0,
            'orders_completed' => 0,
            'on_time_rate' => 0,
            'profile_completeness' => 0,
        ]);

        $user->refresh()->designerProfile->recalculateCompleteness();

        return $user->refresh();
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
        // The sanctum guard is a RequestGuard and has no login() method —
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
     * is also wiped — the count is purely informational).
     */
    public function signOutAllDevices(User $user): int
    {
        $user->tokens()->delete();

        // The `database` session driver stores rows keyed by `user_id`.
        // Deleting them invalidates every browser session this user holds —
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
     * Link any unlinked internal orders that match this user's phone number.
     */
    public function linkOrdersByPhone(User $user): int
    {
        if (! $user->phone) {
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
     * Claim every orphan record (orders + measurements) keyed by this
     * user's phone, in a single transaction so a failure mid-claim doesn't
     * leave the user with half their walk-in history. Safe to call on any
     * code path that produces a freshly-authenticated user — no-ops when
     * the user has no phone on record (e.g. social-login users who never
     * confirmed a phone).
     *
     * @return array{orders: int, measurements: int}
     */
    public function linkOrphansByPhone(User $user): array
    {
        if (! $user->phone) {
            return ['orders' => 0, 'measurements' => 0];
        }

        return DB::transaction(function () use ($user): array {
            return [
                'orders' => $this->linkOrdersByPhone($user),
                'measurements' => $this->measurementService->claimByPhone($user),
            ];
        });
    }
}
