<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Auth\AuthService;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Session;

final readonly class RestoreAccount
{
    public function __construct(
        private AuthService $authService,
    ) {}

    /**
     * @param  array{}  $args
     * @return array{token: ?string, user: \App\Models\User, isNew: bool, claimedOrdersCount: int, claimedMeasurementsCount: int, pendingRestore: null}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $userId = Session::get(AuthService::PENDING_RESTORE_SESSION_KEY);

        if (! is_string($userId) || $userId === '') {
            throw new Error('No pending restore on this session. Sign in with your phone number again to restart the recovery flow.');
        }

        $authResult = $this->authService->restoreSoftDeletedUser($userId);

        Session::forget(AuthService::PENDING_RESTORE_SESSION_KEY);

        $token = $this->authService->loginSession($authResult['user']);

        return [
            'token' => $token,
            'user' => $authResult['user'],
            'isNew' => false,
            'claimedOrdersCount' => $authResult['claimed']['orders'],
            'claimedMeasurementsCount' => $authResult['claimed']['measurements'],
            'pendingRestore' => null,
        ];
    }
}
