<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Measurement;
use App\Models\User;
use App\Services\Style\StyleClassificationException;
use App\Services\Style\StyleClassificationService;
use GraphQL\Error\Error;

final readonly class GenerateStyleProfile
{
    public function __construct(
        private StyleClassificationService $service,
    ) {}

    /**
     * @param  array{measurementId: string, displayUnit?: string}  $args
     * @return array<string, mixed>
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $user */
        $user = auth()->user();

        $measurement = Measurement::query()
            ->where('id', $args['measurementId'])
            ->where('user_id', $user->id)
            ->first();

        if ($measurement === null) {
            throw new Error('Measurement not found.');
        }

        // Whitelist the unit choice so a malicious caller can't smuggle
        // arbitrary text into the Claude prompt. Anything other than
        // 'inches' (case-insensitive) falls back to cm.
        $displayUnit = strtolower((string) ($args['displayUnit'] ?? 'cm')) === 'inches'
            ? 'inches'
            : 'cm';

        try {
            $profile = $this->service->generate($user, $measurement, $displayUnit);
        } catch (StyleClassificationException $e) {
            throw new Error($e->getMessage());
        }

        return $this->presentProfile($profile, $user->fresh()?->style_profile_generated_at);
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array<string, mixed>
     */
    private function presentProfile(array $profile, mixed $generatedAt): array
    {
        return [
            'bodyShape' => $profile['body_shape'] ?? 'rectangle',
            'bodyShapeConfidence' => (float) ($profile['body_shape_confidence'] ?? 0.5),
            'flatteringSilhouettes' => $profile['flattering_silhouettes'] ?? [],
            'colorPalette' => $profile['color_palette'] ?? [],
            'fabricRecommendations' => $profile['fabric_recommendations'] ?? [],
            'recommendedSpecializations' => $profile['recommended_specializations'] ?? [],
            'summary' => $profile['summary'] ?? '',
            'fromFallback' => (bool) ($profile['from_fallback'] ?? false),
            'generatedAt' => $generatedAt,
        ];
    }
}
