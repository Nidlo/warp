<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class SearchClients
{
    /**
     * @param  array{query: string, first?: int}  $args
     * @return Collection<int, User>
     */
    public function __invoke(mixed $root, array $args): Collection
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $user->isDesigner()) {
            throw ValidationException::withMessages([
                'authorization' => ['Only designers can search clients.'],
            ]);
        }

        $search = trim($args['query']);
        $limit = min($args['first'] ?? 10, 25);

        if (mb_strlen($search) < 2) {
            return collect();
        }

        return User::query()
            ->where('id', '!=', $user->id)
            ->where(function ($q) use ($search) {
                $q->where('phone', 'ILIKE', "%{$search}%")
                    ->orWhere('first_name', 'ILIKE', "%{$search}%")
                    ->orWhere('last_name', 'ILIKE', "%{$search}%")
                    ->orWhereRaw(
                        "CONCAT(first_name, ' ', last_name) ILIKE ?",
                        ["%{$search}%"]
                    );
            })
            ->orderBy('first_name')
            ->limit($limit)
            ->get();
    }
}
