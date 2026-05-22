<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\PaymentLink;

/**
 * Look up a payment link by its public token. Returns null (not 404)
 * for missing / revoked / unknown tokens so the FE can render a
 * friendly "this link is no longer valid" state without a thrown error.
 *
 * Slice 2: wrapped in @guard, so only logged-in users can open it.
 * Slice 3: drop the guard for unauthenticated public access (add
 * throttling at the same time).
 */
final readonly class PaymentLinkByToken
{
    /**
     * @param  array{token: string}  $args
     */
    public function __invoke(mixed $root, array $args): ?PaymentLink
    {
        return PaymentLink::query()
            ->where('token', $args['token'])
            ->first();
    }
}
