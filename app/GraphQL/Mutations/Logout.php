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

        return true;
    }
}
