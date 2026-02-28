<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\MomoNetwork;
use App\Services\Wallet\WalletService;

final readonly class ResolveMomoAccount
{
    public function __construct(
        private WalletService $walletService,
    ) {}

    /**
     * @param  array{input: array{phone: string, network: string}}  $args
     * @return array{account_name: string, account_number: string}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $input = $args['input'];

        $network = MomoNetwork::from($input['network']);

        return $this->walletService->resolveMomoAccount(
            phone: $input['phone'],
            network: $network,
        );
    }
}
