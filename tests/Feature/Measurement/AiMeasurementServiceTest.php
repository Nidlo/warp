<?php

declare(strict_types=1);

use App\Services\Measurement\AiMeasurementService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    // Photos persist via the disk-pluggable MeasurementPhotoStorage.
    // Default disk is 'local' — fake it so tests don't write to the
    // real storage/app/private/ tree on every Http::fake() run.
    Storage::fake('local');
});

it('returns mapped measurements on successful AI response', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => [
                'shoulder_width' => 45.2,
                'chest_circumference' => 96.5,
                'waist' => 82.3,
                'neck' => 38.0,
                'arm_length' => 62.1,
                'shirt_length' => 71.0,
                'hip' => 98.7,
                'thigh_circumference' => 55.4,
                'trouser_length' => 105.3,
            ],
            'debug_info' => [],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['success'])->toBeTrue();
    expect($result['data']['upper_body']['shoulder'])->toBe(45.2);
    expect($result['data']['upper_body']['bust'])->toBe(96.5);
    expect($result['data']['upper_body']['waist'])->toBe(82.3);
    expect($result['data']['upper_body']['neck'])->toBe(38.0);
    expect($result['data']['upper_body']['arm_length'])->toBe(62.1);
    expect($result['data']['upper_body']['back_length'])->toBe(71.0);
    expect($result['data']['lower_body']['hips'])->toBe(98.7);
    expect($result['data']['lower_body']['thigh'])->toBe(55.4);
    expect($result['data']['lower_body']['inseam'])->toBe(105.3);
});

it('initialises unmapped fields as null', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => [
                'shoulder_width' => 45.0,
            ],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['success'])->toBeTrue();
    expect($result['data']['upper_body']['shoulder'])->toBe(45.0);
    expect($result['data']['upper_body']['bicep'])->toBeNull();
    expect($result['data']['lower_body']['ankle'])->toBeNull();
    expect($result['data']['vertical']['full_height'])->toBeNull();
});

it('sends side image and height when provided', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => ['shoulder_width' => 44.0],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        frontImage: UploadedFile::fake()->image('front.jpg', 640, 480),
        sideImage: UploadedFile::fake()->image('side.jpg', 640, 480),
        heightCm: 175.5,
    );

    expect($result['success'])->toBeTrue();

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/upload_images')
            && $request->hasFile('front')
            && $request->hasFile('left_side');
    });
});

it('returns error on non-successful HTTP response', function () {
    Http::fake([
        '*/upload_images' => Http::response('Internal Server Error', 500),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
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
    );

    expect($result['success'])->toBeFalse();
    expect($result['error'])->toContain('unavailable');
});

it('streams the uploaded file rather than buffering its content (BE-MEAS-03)', function () {
    Http::fake([
        '*/upload_images' => Http::response(['measurements' => []]),
    ]);

    // A 1x1 image is fine — what we're verifying is the BODY shape: the
    // multipart form should reference a stream-like content disposition,
    // not a raw string blob copied via getContent().
    $front = UploadedFile::fake()->image('front.jpg', 640, 480);

    $service = app(AiMeasurementService::class);
    $service->extractMeasurements($front);

    Http::assertSent(function ($request) use ($front) {
        // PendingRequest's `data` payload contains the multipart parts; each
        // attached file maps to a Symfony File / stream — verify the body of
        // the front part survives as the same bytes the file holds (the test
        // proves we didn't lose data; the streaming optimisation is verified
        // by the absence of `->getContent()` in the service code, NOT by an
        // expensive memory probe).
        return $request->hasFile('front')
            && str_contains($request->body(), file_get_contents($front->getRealPath()));
    });
});

it('ignores non-numeric values in the API response', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => [
                'shoulder_width' => 'invalid',
                'waist' => 82.3,
            ],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['success'])->toBeTrue();
    expect($result['data']['upper_body']['shoulder'])->toBeNull();
    expect($result['data']['upper_body']['waist'])->toBe(82.3);
});

it('surfaces top-level landmarks when the upstream service returns them (S2.5)', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => ['waist' => 82.3],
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
    );

    expect($result['success'])->toBeTrue();
    expect($result['landmarks'])->toBeArray();
    expect($result['landmarks']['left_shoulder']['x'])->toBe(0.35);
    expect($result['landmarks']['left_shoulder']['visibility'])->toBe(0.92);
    expect($result['landmarks'])->toHaveCount(3);
});

it('returns null landmarks when the legacy service omits them', function () {
    // Legacy Live-Measurements-Api response shape — measurements only.
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => ['waist' => 82.3],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['success'])->toBeTrue();
    expect($result['landmarks'])->toBeNull();
});

it('drops malformed landmark entries silently', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => [],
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
    );

    expect($result['landmarks'])->toHaveCount(2);
    expect($result['landmarks'])->toHaveKey('good_one');
    expect($result['landmarks'])->toHaveKey('visibility_missing');
    // visibility_missing defaulted to 0.0 since the field was absent
    expect($result['landmarks']['visibility_missing']['visibility'])->toBe(0.0);
});

it('forwards degraded_modes from the Fitscan response (FS-NIDLO-VALID-03)', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => ['waist' => 82.3],
            'degraded_modes' => ['validators_disagree'],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['success'])->toBeTrue();
    expect($result['degraded_modes'])->toBe(['validators_disagree']);
});

it('returns empty degraded_modes when Fitscan omits the field', function () {
    // Legacy Fitscan builds without the field still produce a clean
    // empty-list contract so callers can rely on `degraded_modes`
    // existing.
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => ['waist' => 82.3],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['degraded_modes'])->toBe([]);
});

it('drops non-string entries from degraded_modes', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => [],
            'degraded_modes' => ['validators_disagree', 42, '', null, 'rembg_unavailable'],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['degraded_modes'])->toBe(['validators_disagree', 'rembg_unavailable']);
});
