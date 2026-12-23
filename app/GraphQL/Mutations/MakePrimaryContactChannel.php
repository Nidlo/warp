<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\ContactChannel;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MakePrimaryContactChannel
{
    /**
     * Marks one verified channel primary and every other one not, together.
     *
     * @param  array{id: string}  $args
     */
    public function __invoke(mixed $root, array $args): ContactChannel
    {
        /** @var User $user */
        $user = Auth::user();

        $channel = $user->contactChannels()->findOrFail($args['id']);

        if ($channel->verified_at === null) {
            throw ValidationException::withMessages([
                'id' => ['Finish connecting this app before making it your main one.'],
            ]);
        }

        DB::transaction(function () use ($user, $channel): void {
            $user->contactChannels()->whereKeyNot($channel->id)->update(['is_primary' => false]);
            $channel->update(['is_primary' => true]);
        });

        return $channel->refresh();
    }
}
