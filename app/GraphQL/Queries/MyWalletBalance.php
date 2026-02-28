<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

final class MyWalletBalance
{
    /**
     * @return array{balance: int}
     */
    public function __invoke(mixed $root, array $args): array
    {
        return [
            'balance' => auth()->user()->balanceInt,
        ];
    }
}
