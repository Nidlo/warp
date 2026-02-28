<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use Illuminate\Support\Collection;

final class MyWalletTransactions
{
    public function __invoke(mixed $root, array $args): Collection
    {
        $user = auth()->user();
        $first = (int) ($args['first'] ?? 20);
        $page = (int) ($args['page'] ?? 1);

        $wallet = $user->wallet;

        if ($wallet === null) {
            return collect();
        }

        return $wallet->walletTransactions()
            ->orderByDesc('created_at')
            ->skip(($page - 1) * $first)
            ->take($first)
            ->get()
            ->map(fn ($tx) => [
                'id' => $tx->id,
                'type' => $tx->type,
                'amount' => (int) $tx->amount,
                'confirmed' => $tx->confirmed,
                'meta' => $tx->meta,
                'created_at' => $tx->created_at,
            ]);
    }
}
