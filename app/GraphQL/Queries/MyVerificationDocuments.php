<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\VerificationDocument;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

final class MyVerificationDocuments
{
    /**
     * @return Collection<int, VerificationDocument>
     */
    public function __invoke(mixed $_, array $args): Collection
    {
        return VerificationDocument::where('user_id', Auth::id())
            ->orderByDesc('created_at')
            ->get();
    }
}
