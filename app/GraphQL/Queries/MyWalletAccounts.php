<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Services\Wallet\WalletHolder;
use Illuminate\Support\Collection;

final readonly class MyWalletAccounts
{
    public function __construct(private WalletHolder $holder) {}

    public function __invoke(mixed $root, array $args): Collection
    {
        return $this->holder->forRequest(auth()->user())->walletAccounts()->orderByDesc('is_primary')->get();
    }
}
