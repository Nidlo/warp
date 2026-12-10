<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Auth\AuthService;

final readonly class BecomeDesigner
{
    public function __construct(
        private AuthService $authService,
    ) {}

    /**
     * @param  array{inviteCode?: string|null}  $args
     */
    public function __invoke(mixed $root, array $args): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $this->authService->becomeDesigner($user, $args['inviteCode'] ?? null);
    }
}
