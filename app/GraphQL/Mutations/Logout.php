<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Auth\AuthService;

final readonly class Logout
{
    public function __construct(
        private AuthService $authService,
    ) {}

    /**
     * @param  array{}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = auth()->user();
        $this->authService->revokeAllTokens($user);

        // Clear the device's FCM token so the next sign-in on this device
        // doesn't inherit pushes meant for the previous user. Without this,
        // logging out + logging in as someone else on a shared device would
        // still receive the previous user's notifications until their token
        // refreshes naturally.
        if ($user->fcm_token !== null) {
            $user->update(['fcm_token' => null]);
        }

        return true;
    }
}
