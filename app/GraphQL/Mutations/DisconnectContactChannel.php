<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\ConsentSource;
use App\Models\User;
use App\Services\Messaging\ConsentRecorder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class DisconnectContactChannel
{
    public function __construct(private readonly ConsentRecorder $consents) {}

    /**
     * Deletes the channel and records the withdrawn consent. Scoped to the
     * caller's own channels, so another user's id is simply not found.
     *
     * @param  array{id: string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();

        $channel = $user->contactChannels()->findOrFail($args['id']);

        DB::transaction(function () use ($user, $channel): void {
            $channel->delete();
            $this->consents->record($user, null, $channel->channel->value, false, ConsentSource::Disconnect);
        });

        return true;
    }
}
