<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Specialization;
use Illuminate\Support\Collection;

final class Specializations
{
    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function __invoke(): Collection
    {
        return Specialization::orderBy('name')->get()->map(fn (Specialization $s) => [
            'id' => $s->id,
            'name' => $s->name,
            'slug' => $s->slug,
            'isQuickFilter' => $s->is_quick_filter,
        ]);
    }
}
