<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

final readonly class RegisterFcmToken
{
    /**
     * @param  array{token: string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();

        $user->update(['fcm_token' => $args['token']]);

        return true;
    }
}
