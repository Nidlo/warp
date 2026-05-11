<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;

final readonly class MyStyleProfile
{
    /**
     * @param  array{}  $args
     * @return array<string, mixed>|null
     */
    public function __invoke(mixed $root, array $args): ?array
    {
        /** @var User $user */
        $user = auth()->user();

        $profile = $user->style_profile;
        if (! is_array($profile) || $profile === []) {
            return null;
        }

        return [
            'bodyShape' => $profile['body_shape'] ?? 'rectangle',
            'bodyShapeConfidence' => (float) ($profile['body_shape_confidence'] ?? 0.5),
            'flatteringSilhouettes' => $profile['flattering_silhouettes'] ?? [],
            'colorPalette' => $profile['color_palette'] ?? [],
            'fabricRecommendations' => $profile['fabric_recommendations'] ?? [],
            'recommendedSpecializations' => $profile['recommended_specializations'] ?? [],
            'summary' => $profile['summary'] ?? '',
            'fromFallback' => (bool) ($profile['from_fallback'] ?? false),
            'generatedAt' => $user->style_profile_generated_at,
        ];
    }
}
