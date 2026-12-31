<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\FeatureKey;
use App\Models\DesignerProfile;
use App\Models\Organization;
use App\Models\Review;
use App\Models\User;
use App\Services\FeatureSwitches;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The public atelier page. Builds the answer field by field from public
 * data only, so nothing private can reach it by accident: members appear
 * only through their public designer profile, and a portfolio only when
 * its designer made it public.
 */
final readonly class AtelierShowroom
{
    private const PORTFOLIO_LIMIT = 12;

    private const REVIEW_LIMIT = 10;

    public function __construct(private FeatureSwitches $features) {}

    /**
     * @param  array{slug: string}  $args
     * @return array<string, mixed>|null
     */
    public function __invoke(mixed $root, array $args): ?array
    {
        $atelier = Organization::query()->where('slug', $args['slug'])->first();
        if ($atelier === null || ! $this->features->isOn(FeatureKey::Ateliers, null, $atelier)) {
            return null;
        }

        $profiles = $this->designerProfiles($atelier);
        $reviews = Review::query()->visible()->whereHas('order', fn (Builder $order) => $order->where('organization_id', $atelier->id));

        return [
            'id' => $atelier->id,
            'name' => $atelier->name,
            'slug' => $atelier->slug,
            'description' => $atelier->description,
            'logoUrl' => $atelier->logo_url,
            'city' => $atelier->city,
            'countryCode' => $atelier->country_code,
            'isAcceptingOrders' => (bool) $profiles->first(fn (DesignerProfile $p) => $p->user_id === $atelier->owner_id)?->is_accepting_orders,
            'members' => $profiles->map(fn (DesignerProfile $p): array => [
                'displayName' => $p->display_name ?? $this->userOf($p)?->first_name ?? 'Designer',
                'avatarUrl' => $this->userOf($p)?->avatar_url,
                'designerSlug' => $p->slug,
                'isOwner' => $p->user_id === $atelier->owner_id,
            ])->all(),
            'portfolio' => $this->portfolio($profiles),
            'ratingAvg' => round((float) (clone $reviews)->avg('rating'), 2),
            'totalReviews' => (clone $reviews)->count(),
            'reviews' => $reviews->with('reviewer')->latest()->take(self::REVIEW_LIMIT)->get(),
        ];
    }

    /**
     * Open ateliers for the sitemap, only while ateliers are on for everyone.
     *
     * @return array<int, array{slug: string, updatedAt: mixed}>
     */
    public function slugs(): array
    {
        if (! $this->features->isOn(FeatureKey::Ateliers)) {
            return [];
        }

        return Organization::query()
            ->whereNotNull('slug')
            ->orderByDesc('updated_at')
            ->get(['slug', 'updated_at'])
            ->map(fn (Organization $atelier): array => ['slug' => $atelier->slug, 'updatedAt' => $atelier->updated_at])
            ->all();
    }

    /**
     * The owner, then the members who hold a designer profile.
     *
     * @return Collection<int, DesignerProfile>
     */
    private function designerProfiles(Organization $atelier): Collection
    {
        $userIds = $atelier->members()->pluck('user_id')->prepend($atelier->owner_id)->unique();

        return DesignerProfile::query()
            ->whereIn('user_id', $userIds)
            ->whereNotNull('slug')
            ->with('user')
            ->get()
            ->sortBy(fn (DesignerProfile $p): string => ($p->user_id === $atelier->owner_id ? '0' : '1').($p->display_name ?? ''))
            ->values();
    }

    private function userOf(DesignerProfile $profile): ?User
    {
        /** @var User|null $user */
        $user = $profile->user;

        return $user;
    }

    /**
     * @param  Collection<int, DesignerProfile>  $profiles
     * @return array<int, array{url: string, thumbnailUrl: ?string, caption: ?string}>
     */
    private function portfolio(Collection $profiles): array
    {
        return $profiles
            ->filter(fn (DesignerProfile $p): bool => $p->isSectionPublic('portfolio'))
            ->flatMap(fn (DesignerProfile $p): array => is_array($p->portfolio_images) ? $p->portfolio_images : [])
            ->filter(fn (mixed $image): bool => is_array($image) && is_string($image['url'] ?? null))
            ->take(self::PORTFOLIO_LIMIT)
            ->map(fn (array $image): array => [
                'url' => $image['url'],
                'thumbnailUrl' => $image['thumbnail_url'] ?? null,
                'caption' => $image['caption'] ?? null,
            ])
            ->values()
            ->all();
    }
}
