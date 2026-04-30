<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;

class AuthService
{
    public function __construct(
        private readonly PhoneValidationService $phoneValidation,
    ) {}

    /**
     * Find or create a user by phone number after OTP verification.
     *
     * @return array{user: User, is_new: bool}
     */
    public function findOrCreateByPhone(string $phone): array
    {
        $phone = PhoneValidationService::normalize($phone);

        $user = User::where('phone', $phone)->first();

        if ($user) {
            $user->update([
                'phone_verified_at' => $user->phone_verified_at ?? now(),
                'is_verified' => true,
                'last_active_at' => now(),
            ]);

            $this->linkOrdersByPhone($user);

            return ['user' => $user, 'is_new' => false];
        }

        $user = DB::transaction(function () use ($phone) {
            $newUser = User::create([
                'phone' => $phone,
                'country_code' => $this->phoneValidation->detectCountry($phone),
                'phone_verified_at' => now(),
                'is_verified' => true,
                'last_active_at' => now(),
            ]);

            $this->linkOrdersByPhone($newUser);

            return $newUser;
        });

        return ['user' => $user, 'is_new' => true];
    }

    /**
     * Find or create a user from a social provider (Google/Apple).
     *
     * @return array{user: User, is_new: bool}
     */
    public function findOrCreateBySocialProvider(
        string $provider,
        string $providerId,
        ?string $email,
        ?string $firstName,
        ?string $lastName,
    ): array {
        $providerColumn = match ($provider) {
            'google' => 'google_id',
            'apple' => 'apple_id',
            default => throw new \InvalidArgumentException("Unsupported provider: {$provider}"),
        };

        $user = User::where($providerColumn, $providerId)->first();

        if ($user) {
            $user->update(['last_active_at' => now()]);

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

                return ['user' => $user, 'is_new' => false];
            }
        }

        $user = DB::transaction(fn () => User::create([
            'email' => $email,
            'first_name' => $firstName,
            'last_name' => $lastName,
            $providerColumn => $providerId,
            'email_verified_at' => $email ? now() : null,
            'is_verified' => true,
            'last_active_at' => now(),
        ]));

        return ['user' => $user, 'is_new' => true];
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

        return $user->refresh();
    }

    /**
     * Mark the user as onboarded (idempotent).
     */
    public function completeOnboarding(User $user): User
    {
        if ($user->onboarded_at === null) {
            $user->update(['onboarded_at' => now()]);
        }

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
        // Start session-based auth (sets httpOnly cookie)
        Auth::login($user);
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
}
