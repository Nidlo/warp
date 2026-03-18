<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\DesignerProfile;

final readonly class DesignerSlugs
{
    /**
     * @return array<int, array{slug: string, updatedAt: string}>
     */
    public function __invoke(): array
    {
        return DesignerProfile::query()
            ->where('profile_completeness', '>=', 70)
            ->whereNotNull('slug')
            ->select(['slug', 'updated_at'])
            ->orderBy('updated_at', 'desc')
            ->get()
            ->map(fn (DesignerProfile $p) => [
                'slug' => $p->slug,
                'updatedAt' => $p->updated_at,
            ])
            ->all();
    }
}
