<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\MomoNetwork;
use App\Enums\WalletType;
use App\Models\WalletAccount;
use App\Services\Wallet\WalletHolder;
use App\Services\Wallet\WalletService;

final readonly class AddWalletAccount
{
    public function __construct(
        private WalletService $walletService,
        private WalletHolder $holder,
    ) {}

    /**
     * @param  array{input: array{accountNumber: string, accountName: string, network: string}}  $args
     */
    public function __invoke(mixed $root, array $args): WalletAccount
    {
        $input = $args['input'];
        $holder = $this->holder->forRequest(auth()->user());
        $network = MomoNetwork::from($input['network']);

        return $this->walletService->addAndVerifyWallet(
            holder: $holder,
            type: WalletType::Momo,
            accountNumber: $input['accountNumber'],
            accountName: $input['accountName'],
            network: $network,
        );
    }
}
