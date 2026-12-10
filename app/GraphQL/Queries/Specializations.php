<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Specialization;
use Illuminate\Database\Eloquent\Collection;

final class Specializations
{
    /**
     * @return Collection<int, Specialization>
     */
    public function __invoke(): Collection
    {
        // Filter out pending (user-suggested, not yet admin-approved)
        // entries - admin tooling has its own dedicated query for
        // moderation. (BE-NIDLO-LOOKUP-08)
        return Specialization::approved()->orderBy('name')->get();
    }
}
