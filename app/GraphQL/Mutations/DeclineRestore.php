<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Auth\AuthService;
use Illuminate\Support\Facades\Session;

final readonly class DeclineRestore
{
    /**
     * @param  array{}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        Session::forget(AuthService::PENDING_RESTORE_SESSION_KEY);

        return true;
    }
}
