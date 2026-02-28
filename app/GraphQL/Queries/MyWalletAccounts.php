<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use Illuminate\Support\Collection;

final class MyWalletAccounts
{
    public function __invoke(mixed $root, array $args): Collection
    {
        return auth()->user()->walletAccounts()->orderByDesc('is_primary')->get();
    }
}
