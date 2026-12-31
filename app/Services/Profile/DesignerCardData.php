<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Models\DesignerProfile;
use App\Models\User;

/** The DesignerCard GraphQL shape, built from a user with their designer profile loaded. */
final class DesignerCardData
{
    /**
     * @return array<string, mixed>
     */
    public static function from(User $user): array
    {
        /** @var DesignerProfile|null $profile */
        $profile = $user->designerProfile;

        return [
            'id' => $user->id,
            'firstName' => $user->first_name,
            'lastName' => $user->last_name,
            'fullName' => $user->getAttribute('full_name'),
            'displayName' => $profile?->display_name,
            'slug' => $profile?->slug,
            'avatarUrl' => $user->avatar_url,
            'city' => $user->city,
            'specializations' => $profile?->specializations,
            'pricingMin' => $profile?->pricing_min,
            'pricingMax' => $profile?->pricing_max,
            'ratingAvg' => (float) ($profile->rating_avg ?? 0),
            'totalReviews' => $profile->total_reviews ?? 0,
            'ordersCompleted' => $profile->orders_completed ?? 0,
            'isAcceptingOrders' => $profile->is_accepting_orders ?? true,
            'profileCompleteness' => $profile->profile_completeness ?? 0,
            'distance' => $user->distance ?? null,
        ];
    }
}
