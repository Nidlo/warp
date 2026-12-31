<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\Organization;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\Context\ActiveContext;
use GraphQL\Error\Error;

/**
 * Whose payout accounts the signed-in user is managing: the atelier when
 * they act inside one, which only its owner may do, else their own.
 */
final readonly class WalletHolder
{
    /**
     * @throws Error when a member who is not the owner acts inside an atelier
     */
    public function forRequest(User $user): User|Organization
    {
        $atelier = app()->bound(ActiveContext::class) ? app(ActiveContext::class)->atelier : null;
        if ($atelier === null) {
            return $user;
        }

        if (! $atelier->isOwnedBy($user)) {
            throw new Error(AtelierService::OWNER_ONLY);
        }

        return $atelier;
    }
}
