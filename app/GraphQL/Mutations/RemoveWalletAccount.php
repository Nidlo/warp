<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\WalletAccount;
use App\Services\Wallet\WalletService;
use Illuminate\Validation\ValidationException;

final readonly class RemoveWalletAccount
{
    public function __construct(
        private WalletService $walletService,
    ) {}

    public function __invoke(mixed $root, array $args): bool
    {
        $user = auth()->user();
        $wallet = WalletAccount::findOrFail($args['walletAccountId']);

        if ($wallet->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'wallet' => 'This wallet account does not belong to you.',
            ]);
        }

        $this->walletService->removeWallet($wallet);

        return true;
    }
}
