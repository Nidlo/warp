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
        return Specialization::orderBy('name')->get();
    }
}
