<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\WalletAccount;
use App\Services\Wallet\WalletHolder;
use App\Services\Wallet\WalletService;
use Illuminate\Validation\ValidationException;

final readonly class RemoveWalletAccount
{
    public function __construct(
        private WalletService $walletService,
        private WalletHolder $holder,
    ) {}

    public function __invoke(mixed $root, array $args): bool
    {
        $holder = $this->holder->forRequest(auth()->user());
        $wallet = WalletAccount::findOrFail($args['walletAccountId']);

        if (! $wallet->holder()->is($holder)) {
            throw ValidationException::withMessages([
                'wallet' => 'This wallet account does not belong to you.',
            ]);
        }

        $this->walletService->removeWallet($wallet);

        return true;
    }
}
