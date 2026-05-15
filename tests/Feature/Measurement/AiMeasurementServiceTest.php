<?php

declare(strict_types=1);

use App\Services\Fitscan\FitscanIntegrationSettings;
use App\Services\Measurement\AiMeasurementService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

// `system_settings` (tenant_api_key) leaks between cases without isolation -
// the "X-API-Key attached" test would taint the "omits when unconfigured"
// case otherwise. Lazy variant matches the existing pattern (S6 isolation).
uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // Photos persist via the disk-pluggable MeasurementPhotoStorage. The
    // default disk is 'local' - fake it so tests don't write to the real
    // storage/app/private/ tree on every Http::fake() run.
    Storage::fake('local');
});

/**
 * Build a Fitscan-shaped value envelope. Fitscan emits each metric as
 * `{value_cm, confidence, source}` (`SingleMeasurementOut`); the service
 * unwraps `value_cm`. Defaults match a typical successful response.
 *
 * @return array{value_cm: float, confidence: float, source: string}
 */
function fitscanValue(float $cm, float $confidence = 0.92, string $source = 'silhouette'): array
{
    return ['value_cm' => $cm, 'confidence' => $confidence, 'source' => $source];
}

it('returns mapped measurements on successful Fitscan response', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'shoulder_cm' => fitscanValue(45.2),
            'bust_cm' => fitscanValue(96.5),
            'waist_cm' => fitscanValue(82.3),
            'neck_cm' => fitscanValue(38.0),
            'sleeve_length_cm' => fitscanValue(62.1),
            'nape_to_waist_cm' => fitscanValue(41.0),
            'hip_cm' => fitscanValue(98.7),
            'thigh_cm' => fitscanValue(55.4),
            'inseam_cm' => fitscanValue(76.3),
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 175.0,
    );

    expect($result['success'])->toBeTrue();
    expect($result['data']['upper_body']['shoulder'])->toBe(45.2);
    expect($result['data']['upper_body']['bust'])->toBe(96.5);
    expect($result['data']['upper_body']['waist'])->toBe(82.3);
    expect($result['data']['upper_body']['neck'])->toBe(38.0);
    expect($result['data']['upper_body']['arm_length'])->toBe(62.1);
    expect($result['data']['upper_body']['back_length'])->toBe(41.0);
    expect($result['data']['lower_body']['hips'])->toBe(98.7);
    expect($result['data']['lower_body']['thigh'])->toBe(55.4);
    expect($result['data']['lower_body']['inseam'])->toBe(76.3);
});

it('initialises unmapped fields as null', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'shoulder_cm' => fitscanValue(45.0),
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 170.0,
    );

    expect($result['success'])->toBeTrue();
    expect($result['data']['upper_body']['shoulder'])->toBe(45.0);
    expect($result['data']['upper_body']['bicep'])->toBeNull();
    expect($result['data']['lower_body']['ankle'])->toBeNull();
    expect($result['data']['vertical']['waist_to_floor'])->toBeNull();
});

it('hits /api/v1/measure with the image field and height_cm form value', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'shoulder_cm' => fitscanValue(44.0),
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $service->extractMeasurements(
        frontImage: UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 175.5,
        subjectId: 'user-uuid-1',
    );

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/api/v1/measure')
            && $request->hasFile('image')
            && str_contains($request->body(), 'height_cm')
            && str_contains($request->body(), '175.5')
            && str_contains($request->body(), 'subject_id')
            && str_contains($request->body(), 'user-uuid-1');
    });
});

it('does not forward the side image to Fitscan (front-view-only pipeline)', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'shoulder_cm' => fitscanValue(44.0),
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $service->extractMeasurements(
        frontImage: UploadedFile::fake()->image('front.jpg', 640, 480),
        sideImage: UploadedFile::fake()->image('side.jpg', 640, 480),
        heightCm: 175.5,
    );

    Http::assertSent(function ($request) {
        // The legacy `left_side` part must not appear in Fitscan's body -
        // /api/v1/measure rejects unknown form fields.
        return $request->hasFile('image')
            && ! $request->hasFile('left_side')
            && ! $request->hasFile('side');
    });
});

it('attaches X-API-Key when a tenant key is configured', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'shoulder_cm' => fitscanValue(44.0),
        ]),
    ]);

    $settings = app(FitscanIntegrationSettings::class);
    $settings->setTenantApiKey('test-tenant-key-abc123');

    $service = app(AiMeasurementService::class);
    $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 175.0,
    );

    Http::assertSent(function ($request) {
        return $request->hasHeader('X-API-Key', 'test-tenant-key-abc123');
    });
});

it('omits X-API-Key header when no tenant key is configured', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'shoulder_cm' => fitscanValue(44.0),
        ]),
    ]);

    config()->set('services.fitscan.api_key', null);

    $service = app(AiMeasurementService::class);
    $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 175.0,
    );

    Http::assertSent(function ($request) {
        return ! $request->hasHeader('X-API-Key');
    });
});

it('returns error on non-successful HTTP response', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response('Internal Server Error', 500),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 170.0,
    );

    expect($result['success'])->toBeFalse();
    expect($result['error'])->toContain('returned an error');
});

it('returns error on connection failure', function () {
    Http::fake(function () {
        throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
    });

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 170.0,
    );

    expect($result['success'])->toBeFalse();
    expect($result['error'])->toContain('unavailable');
});

it('streams the uploaded file rather than buffering its content (BE-MEAS-03)', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
        ]),
    ]);

    $front = UploadedFile::fake()->image('front.jpg', 640, 480);

    $service = app(AiMeasurementService::class);
    $service->extractMeasurements($front, heightCm: 170.0);

    Http::assertSent(function ($request) use ($front) {
        // The streaming optimisation is verified by the absence of
        // `->getContent()` in the service - this test asserts the
        // multipart body still carries the original bytes.
        return $request->hasFile('image')
            && str_contains($request->body(), file_get_contents($front->getRealPath()));
    });
});

it('ignores non-numeric values in the API response', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'shoulder_cm' => ['value_cm' => 'invalid', 'confidence' => 0.5, 'source' => 'silhouette'],
            'waist_cm' => fitscanValue(82.3),
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 170.0,
    );

    expect($result['success'])->toBeTrue();
    expect($result['data']['upper_body']['shoulder'])->toBeNull();
    expect($result['data']['upper_body']['waist'])->toBe(82.3);
});

it('tolerates a bare-numeric measurement shape (forward/backward compat)', function () {
    // Should the upstream service ever flatten its envelope, the mapper
    // must still extract the value rather than dropping the field.
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'waist_cm' => 82.3,
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 170.0,
    );

    expect($result['data']['upper_body']['waist'])->toBe(82.3);
});

it('surfaces top-level landmarks when Fitscan returns them (S2.5)', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'waist_cm' => fitscanValue(82.3),
            'landmarks' => [
                'left_shoulder' => ['x' => 0.35, 'y' => 0.21, 'visibility' => 0.92],
                'right_shoulder' => ['x' => 0.65, 'y' => 0.21, 'visibility' => 0.91],
                'left_hip' => ['x' => 0.40, 'y' => 0.55, 'visibility' => 0.78],
            ],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 170.0,
    );

    expect($result['success'])->toBeTrue();
    expect($result['landmarks'])->toBeArray();
    expect($result['landmarks']['left_shoulder']['x'])->toBe(0.35);
    expect($result['landmarks']['left_shoulder']['visibility'])->toBe(0.92);
    expect($result['landmarks'])->toHaveCount(3);
});

it('returns null landmarks when the response omits them', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'waist_cm' => fitscanValue(82.3),
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 170.0,
    );

    expect($result['success'])->toBeTrue();
    expect($result['landmarks'])->toBeNull();
});

it('drops malformed landmark entries silently', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'landmarks' => [
                'good_one' => ['x' => 0.5, 'y' => 0.5, 'visibility' => 0.9],
                'no_y' => ['x' => 0.4],
                'wrong_type' => 'not-a-dict',
                'visibility_missing' => ['x' => 0.3, 'y' => 0.6],
            ],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 170.0,
    );

    expect($result['landmarks'])->toHaveCount(2);
    expect($result['landmarks'])->toHaveKey('good_one');
    expect($result['landmarks'])->toHaveKey('visibility_missing');
    expect($result['landmarks']['visibility_missing']['visibility'])->toBe(0.0);
});

it('forwards degraded_modes from the Fitscan response (FS-NIDLO-VALID-03)', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'waist_cm' => fitscanValue(82.3),
            'degraded_modes' => ['validators_disagree'],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 170.0,
    );

    expect($result['success'])->toBeTrue();
    expect($result['degraded_modes'])->toBe(['validators_disagree']);
});

it('returns empty degraded_modes when Fitscan omits the field', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'waist_cm' => fitscanValue(82.3),
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 170.0,
    );

    expect($result['degraded_modes'])->toBe([]);
});

it('drops non-string entries from degraded_modes', function () {
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'degraded_modes' => ['validators_disagree', 42, '', null, 'rembg_unavailable'],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
        heightCm: 170.0,
    );

    expect($result['degraded_modes'])->toBe(['validators_disagree', 'rembg_unavailable']);
});
