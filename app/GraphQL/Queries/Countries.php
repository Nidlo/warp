<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Country;
use Illuminate\Database\Eloquent\Collection;

final class Countries
{
    /**
     * @param  array{activeOnly?: bool}  $args
     * @return Collection<int, Country>
     */
    public function __invoke(mixed $_, array $args): Collection
    {
        $query = Country::query()->orderBy('sort_order')->orderBy('name');

        if (($args['activeOnly'] ?? true) === true) {
            $query->where('is_active', true);
        }

        return $query->get();
    }
}
