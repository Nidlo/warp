<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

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

        // Transform User models into DesignerCard shape
        $cards = $result['data']->map(fn ($user) => [
            'id' => $user->id,
            'firstName' => $user->first_name,
            'lastName' => $user->last_name,
            'fullName' => $user->full_name,
            'displayName' => $user->designerProfile?->display_name,
            'slug' => $user->designerProfile?->slug,
            'avatarUrl' => $user->avatar_url,
            'city' => $user->city,
            'specializations' => $user->designerProfile?->specializations,
            'pricingMin' => $user->designerProfile?->pricing_min,
            'pricingMax' => $user->designerProfile?->pricing_max,
            'ratingAvg' => (float) ($user->designerProfile?->rating_avg ?? 0),
            'totalReviews' => $user->designerProfile?->total_reviews ?? 0,
            'ordersCompleted' => $user->designerProfile?->orders_completed ?? 0,
            'isAcceptingOrders' => $user->designerProfile?->is_accepting_orders ?? true,
            'profileCompleteness' => $user->designerProfile?->profile_completeness ?? 0,
            'distance' => $user->distance ?? null,
        ]);

        return [
            'data' => $cards->all(),
            'paginatorInfo' => $result['paginatorInfo'],
        ];
    }
}
