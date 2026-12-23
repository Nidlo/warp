<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\ContactChannel;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

final class ContactChannels
{
    /**
     * @return Collection<int, ContactChannel>
     */
    public function __invoke(): Collection
    {
        /** @var User $user */
        $user = Auth::user();

        return $user->contactChannels()->orderByDesc('is_primary')->orderBy('created_at')->get();
    }
}
