<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

final class DisconnectContactChannel
{
    /**
     * Deletes the channel. Scoped to the caller's own channels, so another
     * user's id is simply not found.
     *
     * @param  array{id: string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();

        $user->contactChannels()->findOrFail($args['id'])->delete();

        return true;
    }
}
