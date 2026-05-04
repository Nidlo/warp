<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\City;
use Illuminate\Database\Eloquent\Collection;

final class Cities
{
    /**
     * @param  array{}  $_
     * @param  array{countryCode?: string}  $args
     * @return Collection<int, City>
     */
    public function __invoke(mixed $_, array $args): Collection
    {
        // Hide pending (user-suggested, not yet admin-approved) entries
        // from the default location dropdown. (BE-NIDLO-LOOKUP-08)
        $query = City::approved()->orderBy('name');

        if (! empty($args['countryCode'])) {
            $query->where('country_code', $args['countryCode']);
        }

        return $query->get();
    }
}
