<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\PaymentLinkStatus;
use App\Models\PaymentLink;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Designer-only: revoke an unused payment link. No-op when the link is
 * already used or revoked - we still return the current state so the
 * FE can reconcile without throwing.
 */
final readonly class RevokePaymentLink
{
    /**
     * @param  array{linkId: string}  $args
     */
    public function __invoke(mixed $root, array $args): PaymentLink
    {
        /** @var User $user */
        $user = Auth::user();

        $link = PaymentLink::with('order')->findOrFail($args['linkId']);
        /** @var \App\Models\Order|null $order */
        $order = $link->order;

        if ($order === null || $order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'linkId' => ['Only the designer can revoke this link.'],
            ]);
        }

        if ($link->status === PaymentLinkStatus::Active) {
            $link->update(['status' => PaymentLinkStatus::Revoked]);
        }

        return $link->fresh() ?? $link;
    }
}
