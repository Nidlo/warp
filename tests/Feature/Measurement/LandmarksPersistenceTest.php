<?php

declare(strict_types=1);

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
    // AI source but no landmarks in input — e.g. legacy Flask path that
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
                'source' => 'ai_photo',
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

// ────────────────────── S2.5c — photoUrl persistence ──────────────────────

it('persists photo_url + photo_public_id on AI create', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan with photo',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4]],
        source: 'ai_photo',
        photoUrl: 'https://ik.imagekit.io/snad/stitchhub/measurements/foo_abc123.jpg',
        photoPublicId: 'fileId_abc123',
    );

    $fresh = $measurement->fresh();
    expect($fresh->photo_url)->toBe(
        'https://ik.imagekit.io/snad/stitchhub/measurements/foo_abc123.jpg'
    );
    expect($fresh->photo_public_id)->toBe('fileId_abc123');
});

it('exposes photoUrl via the createMeasurement mutation', function () {
    $user = User::factory()->client()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) {
                    id
                    photoUrl
                }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'AI with overlay photo',
                'data' => ['upper_body' => ['bust' => 91.4]],
                'source' => 'ai_photo',
                'photoUrl' => 'https://ik.imagekit.io/snad/x.jpg',
                'photoPublicId' => 'fileId_x',
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.createMeasurement.photoUrl'))
        ->toBe('https://ik.imagekit.io/snad/x.jpg');
});

it('attempts ImageKit cleanup on delete and survives a cleanup failure', function () {
    // PII deletion contract: even if ImageKit is unreachable, the row
    // still deletes. The orphaned asset can be swept later — leaving
    // un-deletable PII is the unacceptable outcome.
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
    );

    // Stub out the ImageKitService so delete() throws — we want to
    // verify the row still gets soft-deleted + PII wiped.
    $this->mock(\App\Services\Media\ImageKitService::class, function ($mock) {
        $mock->shouldReceive('delete')->andThrow(new \RuntimeException('ImageKit down'));
    });

    $service = app(MeasurementService::class);
    expect($service->delete($measurement))->toBeTrue();

    $row = \App\Models\Measurement::withTrashed()->find($measurement->id);
    expect($row->photo_url)->toBeNull();
    expect($row->photo_public_id)->toBeNull();
    expect($row->trashed())->toBeTrue();
});
