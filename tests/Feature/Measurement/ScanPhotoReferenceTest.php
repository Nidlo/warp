<?php

declare(strict_types=1);

use App\Models\Measurement;
use App\Models\MeasurementScanJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Where a measurement's photo is stored comes only from the caller's own
 * completed scan. A client-supplied storage reference would let it read or
 * delete any stored file.
 */
function createMeasurementMutation(): string
{
    return 'mutation ($input: CreateMeasurementInput!) {
        createMeasurement(input: $input) { id source }
    }';
}

it('ignores storage references sent by the client', function (): void {
    $user = User::factory()->client()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => createMeasurementMutation(),
        'variables' => ['input' => [
            'label' => 'Forged',
            'data' => ['upper_body' => ['bust' => 91.4]],
            'source' => 'ai_photo',
            'photoPublicId' => 'fitscan-training-export/all-users.zip',
            'photoDisk' => 'local',
            'photoUrl' => 'https://attacker.example/x.jpg',
        ]],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $row = Measurement::query()->findOrFail($response->json('data.createMeasurement.id'));
    expect($row->photo_public_id)->toBeNull()
        ->and($row->photo_disk)->toBeNull()
        ->and($row->photo_url)->toBeNull()
        // Without a real scan the entry is manual and gets no AI baseline.
        ->and($row->source)->toBe('manual')
        ->and($row->ai_baseline_mm)->toBeNull();
});

it('attaches the photo stored by the caller\'s own scan', function (): void {
    $user = User::factory()->client()->create();
    $scan = MeasurementScanJob::factory()->completed([
        'photoPublicId' => "measurements/{$user->id}/front.jpg",
        'photoDisk' => 'local',
    ])->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => createMeasurementMutation(),
        'variables' => ['input' => [
            'label' => 'Scanned',
            'data' => ['upper_body' => ['bust' => 91.4]],
            'scanJobId' => $scan->id,
        ]],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $row = Measurement::query()->findOrFail($response->json('data.createMeasurement.id'));
    expect($row->photo_public_id)->toBe("measurements/{$user->id}/front.jpg")
        ->and($row->photo_disk)->toBe('local')
        ->and($row->source)->toBe('ai_photo');
});

it('refuses another user\'s scan', function (): void {
    $user = User::factory()->client()->create();
    $other = User::factory()->client()->create();
    $scan = MeasurementScanJob::factory()->completed([
        'photoPublicId' => "measurements/{$other->id}/front.jpg",
        'photoDisk' => 'local',
    ])->create(['user_id' => $other->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => createMeasurementMutation(),
        'variables' => ['input' => [
            'label' => 'Stolen',
            'data' => ['upper_body' => ['bust' => 91.4]],
            'scanJobId' => $scan->id,
        ]],
    ]);

    expect($response->json('errors.0.extensions.validation.scanJobId'))->not->toBeNull();
    expect(Measurement::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('refuses a scan that has not completed', function (): void {
    $user = User::factory()->client()->create();
    $scan = MeasurementScanJob::factory()->running()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => createMeasurementMutation(),
        'variables' => ['input' => [
            'label' => 'Early',
            'data' => ['upper_body' => ['bust' => 91.4]],
            'scanJobId' => $scan->id,
        ]],
    ]);

    expect($response->json('errors.0.extensions.validation.scanJobId'))->not->toBeNull();
});

it('lets one scan photo back only one measurement', function (): void {
    $user = User::factory()->client()->create();
    $scan = MeasurementScanJob::factory()->completed([
        'photoPublicId' => "measurements/{$user->id}/front.jpg",
        'photoDisk' => 'local',
    ])->create(['user_id' => $user->id]);
    $input = [
        'label' => 'Scanned',
        'data' => ['upper_body' => ['bust' => 91.4]],
        'scanJobId' => $scan->id,
    ];

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => createMeasurementMutation(),
        'variables' => ['input' => $input],
    ])->assertJsonMissingPath('errors');

    $second = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => createMeasurementMutation(),
        'variables' => ['input' => [...$input, 'label' => 'Again']],
    ]);

    expect($second->json('errors.0.extensions.validation.scanJobId'))->not->toBeNull();
});

it('rejects malformed landmark payloads', function (array $landmarks): void {
    $user = User::factory()->client()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => createMeasurementMutation(),
        'variables' => ['input' => [
            'label' => 'Bad points',
            'data' => ['upper_body' => ['bust' => 91.4]],
            'landmarks' => $landmarks,
        ]],
    ]);

    expect($response->json('errors.0.extensions.validation.landmarks'))->not->toBeNull();
})->with([
    'string coordinate' => [['left_shoulder' => ['x' => 'evil', 'y' => 0.2]]],
    'missing y' => [['left_shoulder' => ['x' => 0.2]]],
    'extra key' => [['left_shoulder' => ['x' => 0.2, 'y' => 0.2, 'url' => 1]]],
    'nested junk' => [['left_shoulder' => ['x' => 0.2, 'y' => ['a' => 1]]]],
    'bad name' => [['<script>' => ['x' => 0.2, 'y' => 0.2]]],
    'too many points' => [array_fill_keys(array_map(fn ($i) => "p{$i}", range(1, 65)), ['x' => 0.1, 'y' => 0.1])],
]);
