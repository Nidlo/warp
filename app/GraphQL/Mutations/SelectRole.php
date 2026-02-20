<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Auth\AuthService;
use GraphQL\Error\Error;

final readonly class SelectRole
{
    public function __construct(
        private AuthService $authService,
    ) {}

    /**
     * @param  array{}  $args
     */
    public function __invoke(mixed $root, array $args): User
    {
        /** @var User $user */
        $user = auth()->user();
        $role = UserRole::from($args['role']);

        try {
            return $this->authService->selectRole($user, $role);
        } catch (\RuntimeException $e) {
            throw new Error($e->getMessage());
        }
    }
}
