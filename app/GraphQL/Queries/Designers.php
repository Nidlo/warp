<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Services\Profile\DesignerCardData;
use App\Services\Profile\DesignerSearchService;

final readonly class Designers
{
    public function __construct(
        private DesignerSearchService $searchService,
    ) {}

    /**
     * @param  array{}  $_
     * @param  array{input?: array, first?: int, after?: string}  $args
     */
    public function __invoke(mixed $_, array $args): array
    {
        $input = $args['input'] ?? [];
        $first = $args['first'] ?? 20;
        $after = $args['after'] ?? null;

        $filters = [
            'query' => $input['query'] ?? null,
            'city' => $input['city'] ?? null,
            'specializations' => $input['specializations'] ?? null,
            'price_min' => $input['priceMin'] ?? null,
            'price_max' => $input['priceMax'] ?? null,
            'min_rating' => isset($input['minRating']) ? (float) $input['minRating'] : null,
            // Default to filtering OUT paused designers - surfacing unavailable
            // designers in search is confusing UX. Clients can opt in to
            // showing paused designers via `acceptingOnly: false` (used by
            // admin tooling and the "show paused too" toggle).
            // (BE-NIDLO-SEARCH-07)
            'accepting_only' => $input['acceptingOnly'] ?? true,
            'sort_by' => $input['sortBy'] ?? 'recommended',
            'lat' => isset($input['lat']) ? (float) $input['lat'] : null,
            'lng' => isset($input['lng']) ? (float) $input['lng'] : null,
        ];

        $result = $this->searchService->search($filters, $first, $after);

        return [
            'data' => $result['data']->map(DesignerCardData::from(...))->all(),
            'paginatorInfo' => $result['paginatorInfo'],
        ];
    }
}
