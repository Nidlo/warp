<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\OutboundMessage;
use App\Models\User;

/**
 * Gates Filament admin access to the outbound-message log via Spatie
 * permissions. super-admin gets blanket access via `Gate::before` in
 * AppServiceProvider. The log is read-only; create/update/delete are
 * intentionally omitted so Filament denies them by default.
 */
class OutboundMessagePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('messaging.view');
    }

    public function view(User $user, OutboundMessage $message): bool
    {
        return $user->can('messaging.view');
    }

    public function retry(User $user, OutboundMessage $message): bool
    {
        return $user->can('messaging.retry');
    }
}
