<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\FashionInterest;
use Illuminate\Database\Eloquent\Collection;

final class FashionInterests
{
    /**
     * @param  array{category?: string}  $args
     * @return Collection<int, FashionInterest>
     */
    public function __invoke(mixed $_, array $args): Collection
    {
        $query = FashionInterest::query()->orderBy('category')->orderBy('name');

        if (! empty($args['category'])) {
            $query->where('category', $args['category']);
        }

        return $query->get();
    }
}
