<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\MomoNetwork;
use App\Enums\WalletType;
use App\Models\WalletAccount;
use App\Services\Wallet\WalletService;

final readonly class AddWalletAccount
{
    public function __construct(
        private WalletService $walletService,
    ) {}

    /**
     * @param  array{input: array{accountNumber: string, accountName: string, network: string}}  $args
     */
    public function __invoke(mixed $root, array $args): WalletAccount
    {
        $input = $args['input'];
        $user = auth()->user();
        $network = MomoNetwork::from($input['network']);

        return $this->walletService->addAndVerifyWallet(
            user: $user,
            type: WalletType::Momo,
            accountNumber: $input['accountNumber'],
            accountName: $input['accountName'],
            network: $network,
        );
    }
}
