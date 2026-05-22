<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\PaymentLink;

/**
 * Look up a payment link by its public token. Returns null (not 404)
 * for missing / revoked / unknown tokens so the FE can render a
 * friendly "this link is no longer valid" state without a thrown error.
 *
 * Slice 3a: PUBLIC - no auth required. Throttled via the
 * `payment-link-lookup` named limiter (60/min/IP + 30/hour/token) so
 * token enumeration is not a viable attack vector.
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
