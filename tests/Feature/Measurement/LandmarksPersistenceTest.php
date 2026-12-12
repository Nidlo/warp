<?php

declare(strict_types=1);

use App\Models\MeasurementScanJob;
use App\Models\User;
use App\Services\Measurement\MeasurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('persists landmarks_normalized on AI-sourced create', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $landmarks = [
        'left_shoulder' => ['x' => 0.35, 'y' => 0.21, 'visibility' => 0.92],
        'right_shoulder' => ['x' => 0.65, 'y' => 0.21, 'visibility' => 0.91],
        'left_hip' => ['x' => 0.40, 'y' => 0.55, 'visibility' => 0.78],
    ];

    $measurement = $service->create(
        user: $user,
        label: 'AI scan with corrections',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4]],
        source: 'ai_photo',
        landmarks: $landmarks,
    );

    $fresh = $measurement->fresh();
    expect($fresh->landmarks_normalized)->toEqual($landmarks);
});

it('leaves landmarks_normalized null on manual rows', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'Manual entry',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4]],
        source: 'manual',
    );

    expect($measurement->fresh()->landmarks_normalized)->toBeNull();
});

it('leaves landmarks_normalized null when caller omits the parameter', function () {
    // AI source but no landmarks in input - e.g. legacy Flask path that
    // doesn't emit MediaPipe coords.
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan, no landmarks',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4]],
        source: 'ai_photo',
    );

    expect($measurement->fresh()->landmarks_normalized)->toBeNull();
});

it('exposes landmarksNormalized via the createMeasurement mutation', function () {
    $user = User::factory()->client()->create();
    $scan = MeasurementScanJob::factory()->completed([])->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) {
                    id
                    landmarksNormalized
                    source
                }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'AI with overlay',
                'data' => ['upper_body' => ['bust' => 91.4]],
                'scanJobId' => $scan->id,
                'landmarks' => [
                    'left_shoulder' => ['x' => 0.35, 'y' => 0.21, 'visibility' => 0.9],
                ],
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $row = $response->json('data.createMeasurement');
    expect($row['source'])->toBe('ai_photo');
    expect($row['landmarksNormalized']['left_shoulder']['x'])->toBe(0.35);
});

it('returns landmarksNormalized in myMeasurements query', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $service->create(
        user: $user,
        label: 'AI',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4]],
        source: 'ai_photo',
        landmarks: ['left_shoulder' => ['x' => 0.5, 'y' => 0.5, 'visibility' => 0.9]],
    );

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '{ myMeasurements { id landmarksNormalized } }',
    ]);

    $response->assertOk();
    $first = $response->json('data.myMeasurements.0');
    // 0.9 round-trips as a float (avoids the int-coercion of "1.0" via JSON).
    expect($first['landmarksNormalized']['left_shoulder']['visibility'])->toBe(0.9);
});

// ───────── S2.5c - disk-aware photo persistence (local default) ─────────

it('persists photo metadata on AI create (imagekit disk)', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan with photo',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4]],
        source: 'ai_photo',
        photoUrl: 'https://ik.imagekit.io/snad/nidlo/testing/measurements/foo_abc123.jpg',
        photoPublicId: 'fileId_abc123',
        photoDisk: 'imagekit',
    );

    $fresh = $measurement->fresh();
    expect($fresh->photo_url)->toBe(
        'https://ik.imagekit.io/snad/nidlo/testing/measurements/foo_abc123.jpg'
    );
    expect($fresh->photo_public_id)->toBe('fileId_abc123');
    expect($fresh->photo_disk)->toBe('imagekit');
});

it('photoUrl resolver returns the cached CDN URL on imagekit disk', function () {
    $user = User::factory()->client()->create();
    $scan = MeasurementScanJob::factory()->completed([
        'photoUrl' => 'https://ik.imagekit.io/snad/x.jpg',
        'photoPublicId' => 'fileId_x',
        'photoDisk' => 'imagekit',
    ])->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) {
                    id
                    photoUrl
                    photoDisk
                }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'AI with overlay photo',
                'data' => ['upper_body' => ['bust' => 91.4]],
                'scanJobId' => $scan->id,
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.createMeasurement.photoUrl'))
        ->toBe('https://ik.imagekit.io/snad/x.jpg');
    expect($response->json('data.createMeasurement.photoDisk'))->toBe('imagekit');
});

it('photoUrl resolver returns a signed route on local disk', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4]],
        source: 'ai_photo',
        // Local disk: photo_url is null, public_id holds the disk path.
        photoUrl: null,
        photoPublicId: 'measurements/abc-123.jpg',
        photoDisk: 'local',
    );

    expect($measurement->fresh()->photo_disk)->toBe('local');

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '{ myMeasurements { id photoUrl photoDisk } }',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $row = collect($response->json('data.myMeasurements'))
        ->firstWhere('id', $measurement->id);

    expect($row)->not->toBeNull();
    expect($row['photoDisk'])->toBe('local');
    // Signed Laravel route - points back to /api/measurements/.../photo
    expect($row['photoUrl'])->toContain("/api/measurements/{$measurement->id}/photo");
    expect($row['photoUrl'])->toContain('signature=');
});

it('delete clears the photo row + delegates removal to the storage service safely', function () {
    // PII deletion contract: even if the storage backend is unreachable,
    // the row still deletes. The orphaned asset can be swept later -
    // leaving un-deletable PII is the unacceptable outcome.
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4]],
        source: 'ai_photo',
        photoUrl: 'https://ik.imagekit.io/snad/x.jpg',
        photoPublicId: 'fileId_x',
        photoDisk: 'imagekit',
    );

    // Stub the ImageKitService underlying MeasurementPhotoStorage so
    // its delete() throws. The storage service catches internally; the
    // measurement row should still soft-delete + wipe.
    $this->mock(\App\Services\Media\ImageKitService::class, function ($mock) {
        $mock->shouldReceive('delete')->andThrow(new \RuntimeException('ImageKit down'));
    });

    $service = app(MeasurementService::class);
    expect($service->delete($measurement))->toBeTrue();

    $row = \App\Models\Measurement::withTrashed()->find($measurement->id);
    expect($row->photo_url)->toBeNull();
    expect($row->photo_public_id)->toBeNull();
    expect($row->photo_disk)->toBeNull();
    expect($row->trashed())->toBeTrue();
});
