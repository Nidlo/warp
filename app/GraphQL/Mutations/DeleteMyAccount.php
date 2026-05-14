<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Support\Carbon;

final readonly class DeleteMyAccount
{
    public function __construct(
        private AuthService $authService,
    ) {}

    /**
     * @param  array{immediate?: ?bool}  $args
     * @return array{success: bool, immediate: bool, deletedAt: ?Carbon, recoverableUntil: ?Carbon}
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $user */
        $user = auth()->user();
        $immediate = (bool) ($args['immediate'] ?? false);

        if ($immediate) {
            $this->authService->forceDeleteUser($user);

            return [
                'success' => true,
                'immediate' => true,
                'deletedAt' => null,
                'recoverableUntil' => null,
            ];
        }

        $this->authService->softDeleteUser($user);

        $deletedAt = $user->deleted_at ?? now();
        $recoverableUntil = $deletedAt->copy()->addDays(AuthService::RECOVERY_WINDOW_DAYS);

        return [
            'success' => true,
            'immediate' => false,
            'deletedAt' => $deletedAt,
            'recoverableUntil' => $recoverableUntil,
        ];
    }
}
