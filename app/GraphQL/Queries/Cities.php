<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\City;
use Illuminate\Support\Collection;

final class Cities
{
    /**
     * @param  array{}  $_
     * @param  array{countryCode?: string}  $args
     * @return Collection<int, array<string, mixed>>
     */
    public function __invoke(mixed $_, array $args): Collection
    {
        $query = City::orderBy('name');

        if (! empty($args['countryCode'])) {
            $query->where('country_code', $args['countryCode']);
        }

        return $query->get()->map(fn (City $c) => [
            'id' => $c->id,
            'name' => $c->name,
            'countryCode' => $c->country_code,
        ]);
    }
}
