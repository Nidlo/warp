<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Measurement\AiMeasurementService;
use App\Services\Media\MediaValidator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class ExtractAiMeasurements
{
    /**
     * Plausible adult-stature range, cm. Outside this band the scan output
     * would be nonsense even if Fitscan accepted it — we'd rather fail
     * here than persist garbage measurements + a wildly-wrong stored
     * height on the user record.
     */
    private const HEIGHT_MIN_CM = 50;

    private const HEIGHT_MAX_CM = 250;

    public function __construct(
        private AiMeasurementService $aiService,
        private MediaValidator $validator,
    ) {}

    /**
     * @param  array{frontImage: \Illuminate\Http\UploadedFile, sideImage?: \Illuminate\Http\UploadedFile, heightCm?: float}  $args
     * @return array<string, mixed>
     */
    public function __invoke(mixed $root, array $args): array
    {
        // Validate before paying the Fitscan inference cost — a hostile
        // upload should bounce here, not after the model spins up.
        $this->validator->validateImage($args['frontImage'], 'frontImage');
        if (isset($args['sideImage'])) {
            $this->validator->validateImage($args['sideImage'], 'sideImage');
        }

        /** @var User $user */
        $user = Auth::user();

        $heightCm = $this->resolveHeightCm($args, $user);

        $result = $this->aiService->extractMeasurements(
            frontImage: $args['frontImage'],
            sideImage: $args['sideImage'] ?? null,
            heightCm: $heightCm,
            // Opaque per-user token — Fitscan only uses it as the Claude
            // validation consent + correlation id.
            subjectId: (string) $user->id,
        );

        if (! $result['success']) {
            throw ValidationException::withMessages([
                'ai' => [$result['error']],
            ]);
        }

        return [
            'data' => $result['data'],
            'landmarks' => $result['landmarks'] ?? null,
            'photoUrl' => $result['photo_url'] ?? null,
            'photoPublicId' => $result['photo_public_id'] ?? null,
            'photoDisk' => $result['photo_disk'] ?? null,
            'degradedModes' => $result['degraded_modes'] ?? [],
        ];
    }

    /**
     * Resolve the height to send to Fitscan, with a "ask once, remember
     * forever" fallback to `users.height_cm`:
     *
     *   1. Arg supplied → range-validate → persist on the user (overrides
     *      any stored value so users can correct an earlier mistake) → use.
     *   2. Arg absent + user has a stored height → use that.
     *   3. Neither → friendly validation error.
     *
     * Fitscan needs either height_cm or reference_object_cm; the current
     * pipeline only ships the former, so requiring one of (arg, stored)
     * is unavoidable.
     *
     * @param  array{heightCm?: float}  $args
     */
    private function resolveHeightCm(array $args, User $user): float
    {
        if (isset($args['heightCm'])) {
            $height = (float) $args['heightCm'];
            if ($height < self::HEIGHT_MIN_CM || $height > self::HEIGHT_MAX_CM) {
                throw ValidationException::withMessages([
                    'heightCm' => [sprintf(
                        'Height must be between %d and %d cm.',
                        self::HEIGHT_MIN_CM,
                        self::HEIGHT_MAX_CM,
                    )],
                ]);
            }

            // Persist (rounded to whole cm — the user record uses
            // unsigned smallint). Update unconditionally so a corrected
            // height supersedes the previous stored value.
            $rounded = (int) round($height);
            if ($user->height_cm !== $rounded) {
                $user->forceFill(['height_cm' => $rounded])->save();
            }

            return $height;
        }

        if ($user->height_cm !== null) {
            return (float) $user->height_cm;
        }

        throw ValidationException::withMessages([
            'heightCm' => ['Please enter your height in cm so we can scale the measurements. We\'ll remember it for next time.'],
        ]);
    }
}
