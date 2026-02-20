<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AuthService
{
    /**
     * Find or create a user by phone number after OTP verification.
     *
     * @return array{user: User, is_new: bool}
     */
    public function findOrCreateByPhone(string $phone): array
    {
        $phone = $this->normalizePhone($phone);

        $user = User::where('phone', $phone)->first();

        if ($user) {
            $user->update([
                'phone_verified_at' => $user->phone_verified_at ?? now(),
                'is_verified' => true,
                'last_active_at' => now(),
            ]);

            return ['user' => $user, 'is_new' => false];
        }

        $user = DB::transaction(fn () => User::create([
            'phone' => $phone,
            'phone_verified_at' => now(),
            'is_verified' => true,
            'last_active_at' => now(),
        ]));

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
        ?string $name,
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
                    'last_active_at' => now(),
                ]);

                return ['user' => $user, 'is_new' => false];
            }
        }

        // Create new user
        $user = DB::transaction(fn () => User::create([
            'email' => $email,
            'name' => $name,
            $providerColumn => $providerId,
            'email_verified_at' => $email ? now() : null,
            'last_active_at' => now(),
        ]));

        return ['user' => $user, 'is_new' => true];
    }

    /**
     * Set the user's role (one-time operation).
     */
    public function selectRole(User $user, UserRole $role): User
    {
        if ($user->role !== null) {
            throw new \RuntimeException('Role has already been selected and cannot be changed.');
        }

        if ($role === UserRole::Organization) {
            throw new \RuntimeException('Organization role is coming soon.');
        }

        $user->update(['role' => $role]);

        // Create profile for designers
        if ($role === UserRole::Designer) {
            $user->profile()->create([
                'is_accepting_orders' => true,
                'is_organization' => false,
                'rating_avg' => 0,
                'total_reviews' => 0,
                'orders_completed' => 0,
                'on_time_rate' => 0,
                'profile_completeness' => 0,
            ]);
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

    private function normalizePhone(string $phone): string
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
