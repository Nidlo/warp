<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AuthService
{
    /**
     * Find or create a user by phone number after OTP verification.
     *
     * @return array{user: User, is_new: bool}
     */
    public function findOrCreateByPhone(string $phone): array
    {
        $phone = self::normalizePhone($phone);

        $user = User::where('phone', $phone)->first();

        if ($user) {
            $user->update([
                'phone_verified_at' => $user->phone_verified_at ?? now(),
                'is_verified' => true,
                'last_active_at' => now(),
            ]);

            // Link any internal orders created with this phone number
            $this->linkOrdersByPhone($user);

            return ['user' => $user, 'is_new' => false];
        }

        $user = DB::transaction(function () use ($phone) {
            $newUser = User::create([
                'phone' => $phone,
                'country_code' => self::detectCountryFromPhone($phone),
                'phone_verified_at' => now(),
                'is_verified' => true,
                'last_active_at' => now(),
            ]);

            // Link any internal orders created with this phone number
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

        // First try to find by provider ID
        $user = User::where($providerColumn, $providerId)->first();

        if ($user) {
            $user->update(['last_active_at' => now()]);

            return ['user' => $user, 'is_new' => false];
        }

        // Try to find by email for account linking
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

        // Create new user — social login users are verified by definition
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
     * Issue a Sanctum token for the user.
     */
    public function issueToken(User $user, string $deviceName = 'default'): string
    {
        return $user->createToken($deviceName)->plainTextToken;
    }

    /**
     * Revoke all tokens for the user (logout from all devices).
     */
    public function revokeAllTokens(User $user): void
    {
        $user->tokens()->delete();
    }

    /**
     * Detect country code from phone number prefix.
     * Currently defaults to GH (Ghana). Extensible for future multi-country support
     * via a phone_prefixes config or database table.
     */
    public static function detectCountryFromPhone(string $phone): string
    {
        // Phase 1 scope: Ghana only. Default all to GH.
        // Future: load prefix→country mappings from config/database for worldwide support.
        if (str_starts_with($phone, '+233')) {
            return 'GH';
        }

        return 'GH';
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
                'phone' => substr($user->phone, 0, -4) . '****',
                'orders_linked' => $count,
            ]);
        }

        return $count;
    }

    public static function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[\s\-()]/', '', $phone) ?? $phone;

        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            $phone = '+233' . substr($phone, 1);
        }

        if (str_starts_with($phone, '233') && ! str_starts_with($phone, '+233')) {
            $phone = '+' . $phone;
        }

        return $phone;
    }
}
