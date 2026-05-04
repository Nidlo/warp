<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

final readonly class AcceptUpdatedTerms
{
    public function __invoke(): User
    {
        /** @var User $user */
        $user = Auth::user();

        $user->update([
            'terms_accepted_at' => now(),
            'terms_accepted_version' => config('legal.terms_version'),
        ]);

        return $user->refresh();
    }
}
