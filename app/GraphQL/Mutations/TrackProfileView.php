<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\DesignerProfile;
use Illuminate\Support\Facades\Redis;

final readonly class TrackProfileView
{
    public function __invoke(mixed $root, array $args): bool
    {
        $slug = $args['slug'];
        $ip = request()->ip() ?? 'unknown';

        $profile = DesignerProfile::query()
            ->where('slug', $slug)
            ->first();

        if (! $profile) {
            return false;
        }

        // Rate limit: 1 view per IP per profile per hour
        $cacheKey = "profile_view:{$slug}:{$ip}";

        $alreadyViewed = Redis::get($cacheKey);

        if ($alreadyViewed) {
            return true; // Already counted, silently succeed
        }

        Redis::setex($cacheKey, 3600, '1');

        $profile->increment('profile_views_count');
        $profile->increment('profile_views_this_week');

        return true;
    }
}
