<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;

final class Me
{
    /**
     * @param  array{}  $args
     */
    public function __invoke(mixed $root, array $args): User
    {
        /** @var User */
        return auth()->user();
    }
}
