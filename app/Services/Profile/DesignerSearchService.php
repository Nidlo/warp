<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class DesignerSearchService
{
    /**
     * Search designers with filters, sorting, and cursor-based pagination.
     *
     * @param  array{
     *     query?: string,
     *     city?: string,
     *     specializations?: string[],
     *     price_min?: int,
     *     price_max?: int,
     *     min_rating?: float,
     *     accepting_only?: bool,
     *     sort_by?: string,
     *     lat?: float,
     *     lng?: float,
     * }  $filters
     * @return array{data: \Illuminate\Database\Eloquent\Collection, paginatorInfo: array}
     */
    public function search(array $filters, int $first = 20, ?string $after = null): array
    {
        $query = User::query()
            ->whereHas('designerProfile', fn (Builder $q) => $q->searchable())
            ->with('designerProfile');

        $this->applyTextSearch($query, $filters['query'] ?? null);
        $this->applyCityFilter($query, $filters['city'] ?? null);
        $this->applySpecializationsFilter($query, $filters['specializations'] ?? null);
        $this->applyPriceRangeFilter($query, $filters['price_min'] ?? null, $filters['price_max'] ?? null);
        $this->applyRatingFilter($query, $filters['min_rating'] ?? null);
        $this->applyAcceptingFilter($query, $filters['accepting_only'] ?? false);

        $lat = $filters['lat'] ?? null;
        $lng = $filters['lng'] ?? null;

        // Add distance as a computed column when coordinates are provided
        if ($lat !== null && $lng !== null) {
            $query->addSelect([
                'users.*',
                DB::raw($this->haversineExpression((float) $lat, (float) $lng).' AS distance'),
            ]);
        }

        $this->applySorting($query, $filters['sort_by'] ?? 'recommended', $lat, $lng);
        $this->applyCursorPagination($query, $after);

        // Fetch one extra to determine if there are more pages
        $results = $query->limit($first + 1)->get();
        $hasMore = $results->count() > $first;

        if ($hasMore) {
            $results = $results->take($first);
        }

        $lastItem = $results->last();
        $endCursor = $lastItem ? base64_encode($lastItem->id) : null;

        return [
            'data' => $results,
            'paginatorInfo' => [
                'count' => $results->count(),
                'hasMorePages' => $hasMore,
                'endCursor' => $endCursor,
            ],
        ];
    }

    /**
     * Full-text search on user names, display name, and profile bio using ILIKE.
     */
    private function applyTextSearch(Builder $query, ?string $searchQuery): void
    {
        if (! $searchQuery || trim($searchQuery) === '') {
            return;
        }

        $term = '%'.trim($searchQuery).'%';

        $query->where(function (Builder $q) use ($term) {
            $q->where('first_name', 'ILIKE', $term)
                ->orWhere('last_name', 'ILIKE', $term)
                ->orWhereHas('designerProfile', fn (Builder $pq) => $pq
                    ->where('display_name', 'ILIKE', $term)
                    ->orWhere('bio', 'ILIKE', $term));
        });
    }

    /**
     * Filter by city name (exact match, case-insensitive).
     */
    private function applyCityFilter(Builder $query, ?string $city): void
    {
        if (! $city) {
            return;
        }

        $query->where('city', 'ILIKE', $city);
    }

    /**
     * Filter by specializations using PostgreSQL JSONB array overlap.
     * Uses the ?| operator for GIN-indexed performance.
     *
     * @param  string[]|null  $specializations
     */
    private function applySpecializationsFilter(Builder $query, ?array $specializations): void
    {
        if (! $specializations || $specializations === []) {
            return;
        }

        $query->whereHas('designerProfile', function (Builder $q) use ($specializations) {
            // PostgreSQL JSONB array overlap: specializations ?| array['slug1', 'slug2']
            // Use ?? to produce a literal ? for pdo_pgsql (single ? is parsed as a bind placeholder)
            $placeholders = implode(',', array_fill(0, count($specializations), '?'));
            $q->whereRaw(
                "specializations ??| array[{$placeholders}]",
                $specializations,
            );
        });
    }

    /**
     * Filter by price range overlap.
     * A designer matches if their [pricing_min, pricing_max] overlaps with [price_min, price_max].
     */
    private function applyPriceRangeFilter(Builder $query, ?int $priceMin, ?int $priceMax): void
    {
        if ($priceMin === null && $priceMax === null) {
            return;
        }

        $query->whereHas('designerProfile', function (Builder $q) use ($priceMin, $priceMax) {
            if ($priceMin !== null) {
                $q->where('pricing_max', '>=', $priceMin);
            }
            if ($priceMax !== null) {
                $q->where('pricing_min', '<=', $priceMax);
            }
        });
    }

    /**
     * Filter by minimum average rating.
     */
    private function applyRatingFilter(Builder $query, ?float $minRating): void
    {
        if ($minRating === null) {
            return;
        }

        $query->whereHas('designerProfile', fn (Builder $q) => $q->where('rating_avg', '>=', $minRating));
    }

    /**
     * Filter by accepting orders status.
     */
    private function applyAcceptingFilter(Builder $query, bool $acceptingOnly): void
    {
        if (! $acceptingOnly) {
            return;
        }

        $query->whereHas('designerProfile', fn (Builder $q) => $q->acceptingOrders());
    }

    /**
     * Apply sorting to the query.
     */
    private function applySorting(Builder $query, string $sortBy, ?float $lat, ?float $lng): void
    {
        match ($sortBy) {
            'rating' => $query->orderByDesc(
                User::query()
                    ->select('rating_avg')
                    ->from('designer_profiles')
                    ->whereColumn('designer_profiles.user_id', 'users.id')
                    ->limit(1),
            ),
            'price_low' => $query->orderBy(
                User::query()
                    ->select('pricing_min')
                    ->from('designer_profiles')
                    ->whereColumn('designer_profiles.user_id', 'users.id')
                    ->limit(1),
            ),
            'price_high' => $query->orderByDesc(
                User::query()
                    ->select('pricing_max')
                    ->from('designer_profiles')
                    ->whereColumn('designer_profiles.user_id', 'users.id')
                    ->limit(1),
            ),
            'newest' => $query->orderByDesc('users.created_at'),
            'distance' => $lat !== null && $lng !== null
                ? $query->orderByRaw($this->haversineExpression($lat, $lng).' ASC')
                : $query->orderByDesc('users.created_at'),
            default => $this->applyRecommendedSort($query, $lat, $lng), // 'recommended'
        };

        // Secondary sort for deterministic pagination
        $query->orderBy('users.id');
    }

    /**
     * Recommended sort: weighted combination of rating, completeness, and recency.
     * Optionally factors in distance if coordinates are available.
     */
    private function applyRecommendedSort(Builder $query, ?float $lat, ?float $lng): void
    {
        if ($lat !== null && $lng !== null) {
            $distanceExpr = $this->haversineExpression($lat, $lng);
            // Score: high rating + high completeness + recent activity - distance penalty
            $query->orderByRaw("
                (
                    (SELECT rating_avg * 20 + profile_completeness * 0.5
                     FROM designer_profiles WHERE designer_profiles.user_id = users.id LIMIT 1)
                    - LEAST({$distanceExpr}, 500) * 0.1
                ) DESC
            ");
        } else {
            $query->orderByRaw('
                (SELECT rating_avg * 20 + profile_completeness * 0.5
                 FROM designer_profiles WHERE designer_profiles.user_id = users.id LIMIT 1) DESC
            ');
        }
    }

    /**
     * Apply cursor-based pagination (after cursor).
     */
    private function applyCursorPagination(Builder $query, ?string $after): void
    {
        if (! $after) {
            return;
        }

        $decodedId = base64_decode($after, true);

        if ($decodedId === false) {
            return;
        }

        $query->where('users.id', '>', $decodedId);
    }

    /**
     * Haversine formula as a raw SQL expression for PostgreSQL.
     * Returns distance in kilometers between given coordinates and the
     * designer's effective location. Studio (`workshop_lat`/`workshop_lng`
     * on `designer_profiles`) wins when set — that's the shopfront a
     * client is trying to find. Falls back to the user's personal
     * `location_lat`/`location_lng` for designers who haven't pinned a
     * studio yet, then to 0 to avoid NULL contagion in the trig functions.
     */
    private function haversineExpression(float $lat, float $lng): string
    {
        $earthRadius = 6371; // km

        $effectiveLat = $this->effectiveLatSubquery();
        $effectiveLng = $this->effectiveLngSubquery();

        return "({$earthRadius} * acos(
            LEAST(1.0, GREATEST(-1.0,
                cos(radians({$lat}))
                * cos(radians({$effectiveLat}))
                * cos(radians({$effectiveLng}) - radians({$lng}))
                + sin(radians({$lat}))
                * sin(radians({$effectiveLat}))
            ))
        ))";
    }

    private function effectiveLatSubquery(): string
    {
        return 'COALESCE(
            (SELECT workshop_lat FROM designer_profiles WHERE designer_profiles.user_id = users.id LIMIT 1),
            users.location_lat,
            0
        )';
    }

    private function effectiveLngSubquery(): string
    {
        return 'COALESCE(
            (SELECT workshop_lng FROM designer_profiles WHERE designer_profiles.user_id = users.id LIMIT 1),
            users.location_lng,
            0
        )';
    }
}
