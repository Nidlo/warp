<?php

declare(strict_types=1);

namespace App\Services\Style;

use App\Models\Measurement;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Style classification orchestrator. Fetches the user's saved measurement,
 * pulls fashion interests + canonical specialization slugs, calls the
 * Fitscan `/api/v1/style/classify` endpoint, and persists the resulting
 * style profile on the user record.
 *
 * Fitscan handles the actual Anthropic call. This service is the
 * Laravel-side facade that the GraphQL mutation talks to.
 */
class StyleClassificationService
{
    /**
     * Generate (or regenerate) the user's style profile by calling Fitscan
     * with the chosen measurement. Persists the result on
     * `users.style_profile` and stamps `style_profile_generated_at`.
     *
     * @return array<string, mixed> The persisted style_profile payload.
     *
     * @throws StyleClassificationException When Fitscan is unreachable, the
     *                                      measurement doesn't belong to
     *                                      the user, or the response is
     *                                      malformed.
     */
    public function generate(User $user, Measurement $measurement, string $displayUnit = 'cm'): array
    {
        if ($measurement->user_id !== $user->id) {
            throw new StyleClassificationException(
                'Measurement does not belong to the authenticated user.'
            );
        }

        $available = $this->availableSpecializations();
        $payload = $this->callFitscan(
            subjectId: $user->id,
            measurementsMm: $measurement->data_mm ?? [],
            fashionInterests: $this->fashionInterestsFor($user),
            availableSpecializations: $available,
            displayUnit: $displayUnit,
        );

        // Defensive: Claude occasionally invents slugs that aren't in our
        // specializations table. Drop any unknowns before persisting so the
        // frontend never renders a "Designers to explore" chip that links
        // nowhere.
        $payload['recommended_specializations'] = $this->filterKnownSpecializations(
            $payload['recommended_specializations'] ?? [],
            $available,
        );

        $user->update([
            'style_profile' => $payload,
            'style_profile_generated_at' => now(),
        ]);

        return $payload;
    }

    /**
     * @param  array<int, mixed>  $candidates
     * @param  array<int, string>  $known
     * @return array<int, string>
     */
    private function filterKnownSpecializations(array $candidates, array $known): array
    {
        $allow = array_flip($known);

        return array_values(array_filter(
            array_map(static fn ($slug): string => (string) $slug, $candidates),
            static fn (string $slug): bool => isset($allow[$slug]),
        ));
    }

    /**
     * @param  array<string, array<string, float|null>>  $measurementsMm
     * @param  array<int, string>  $fashionInterests
     * @param  array<int, string>  $availableSpecializations
     * @return array<string, mixed>
     */
    private function callFitscan(
        string $subjectId,
        array $measurementsMm,
        array $fashionInterests,
        array $availableSpecializations,
        string $displayUnit = 'cm',
    ): array {
        $base = (string) config('services.fitscan.url');
        $apiKey = (string) config('services.fitscan.api_key');
        $timeout = (int) config('services.fitscan.timeout', 30);

        if ($base === '' || $apiKey === '') {
            throw new StyleClassificationException(
                'Fitscan URL or API key not configured.'
            );
        }

        try {
            $response = Http::withHeaders(['X-API-Key' => $apiKey])
                ->timeout($timeout)
                ->acceptJson()
                ->post(rtrim($base, '/').'/api/v1/style/classify', [
                    'subject_id' => $subjectId,
                    'measurements_mm' => $measurementsMm,
                    'fashion_interests' => $fashionInterests,
                    'available_specializations' => $availableSpecializations,
                    'display_unit' => $displayUnit,
                ]);

            if (! $response->successful()) {
                throw new StyleClassificationException(
                    'Fitscan returned HTTP '.$response->status()
                );
            }

            $body = $response->json();
            if (! is_array($body) || ! isset($body['body_shape'])) {
                Log::warning('Style classification: Fitscan returned malformed payload', [
                    'user_id' => $subjectId,
                    'body' => $body,
                ]);

                // Surface a deterministic fallback rather than throwing -
                // the user gets SOMETHING, the UI shows the "fromFallback"
                // notice + retry CTA. Throwing here would leave the user
                // staring at an error toast with no useful action.
                return $this->fallbackPayload();
            }

            return $body;
        } catch (ConnectionException $e) {
            Log::warning('Style classification: Fitscan unreachable', [
                'user_id' => $subjectId,
                'error' => $e->getMessage(),
            ]);
            throw new StyleClassificationException(
                'Style service is currently unreachable. Please try again later.'
            );
        } catch (StyleClassificationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('Style classification: unexpected error', [
                'user_id' => $subjectId,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);
            throw new StyleClassificationException(
                'Could not generate your style profile. Please try again later.'
            );
        }
    }

    /**
     * @return array<int, string>
     */
    private function fashionInterestsFor(User $user): array
    {
        // Fashion interests live on client_profiles as a JSONB array of
        // slugs (per the Sprint 3 onboarding wizard). Empty list is fine -
        // Claude works from measurements alone if interests are absent.
        $clientProfile = $user->clientProfile;
        if ($clientProfile === null) {
            return [];
        }

        $interests = $clientProfile->fashion_interests ?? [];
        if (! is_array($interests)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($slug): string => (string) $slug,
            $interests
        )));
    }

    /**
     * @return array<int, string>
     */
    private function availableSpecializations(): array
    {
        return Specialization::query()
            ->orderBy('name')
            ->pluck('slug')
            ->filter()
            ->map(fn ($slug): string => (string) $slug)
            ->values()
            ->all();
    }

    /**
     * Deterministic fallback payload returned when Fitscan responds with
     * a malformed body. Mirrors the shape Fitscan's own `_fallback()`
     * produces, with `from_fallback: true` so the frontend can prompt
     * the user to retry or grant photo consent.
     *
     * @return array<string, mixed>
     */
    private function fallbackPayload(): array
    {
        return [
            'body_shape' => 'rectangle',
            'body_shape_confidence' => 0.5,
            'flattering_silhouettes' => [
                'tailored a-line',
                'wrap dress',
                'structured blazer',
            ],
            'color_palette' => ['#1a1612', '#d68a4f', '#fbf7f0', '#5a3a2c'],
            'fabric_recommendations' => ['ankara', 'cotton', 'linen'],
            'recommended_specializations' => [],
            'summary' => "We couldn't generate a personalised style profile yet. "
                .'Try again in a moment, or grant photo consent so we can tailor '
                .'recommendations to your specific shape.',
            'from_fallback' => true,
        ];
    }
}
