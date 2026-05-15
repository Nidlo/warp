<?php

declare(strict_types=1);

use App\Models\Measurement;
use App\Models\User;
use App\Services\Measurement\MeasurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function s1bMeasurementData(): array
{
    return [
        'upper_body' => [
            'bust' => 91.4,    // ≈ 914 mm
            'waist' => 72.0,   // ≈ 720 mm
        ],
        'lower_body' => [
            'hips' => 100.0,   // ≈ 1000 mm
        ],
        'vertical' => [
            'full_height' => 170.0, // 1700 mm
        ],
    ];
}

it('writes data_mm and manual_overrides_mm on manual create, leaves ai_baseline_mm null', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'Manual baseline',
        unit: 'cm',
        data: s1bMeasurementData(),
        source: 'manual',
    );

    $measurement->refresh();
    expect($measurement->data_mm)->toEqual([
        'upper_body' => ['bust' => 914, 'waist' => 720],
        'lower_body' => ['hips' => 1000],
        'vertical' => ['full_height' => 1700],
    ]);
    expect($measurement->ai_baseline_mm)->toBeNull();
    expect($measurement->manual_overrides_mm)->toEqual([]);
    expect($measurement->confirmed_at)->not->toBeNull();
});

it('snapshots ai_baseline_mm = data_mm on AI create', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI extraction',
        unit: 'cm',
        data: s1bMeasurementData(),
        source: 'ai_photo',
    );

    $measurement->refresh();
    expect($measurement->ai_baseline_mm)->toBe($measurement->data_mm);
    expect($measurement->manual_overrides_mm)->toEqual([]);
});

it('converts inches input to mm on create', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'Imperial',
        unit: 'inches',
        data: ['upper_body' => ['bust' => 36]],
        source: 'manual',
    );

    $measurement->refresh();
    // 36 in × 2.54 cm/in × 10 mm/cm = 914.4 mm -> 914 (rounded)
    expect($measurement->data_mm)->toEqual(['upper_body' => ['bust' => 914]]);
});

it('rebuilds data_mm and manual_overrides_mm when data is updated on an AI row', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI extraction',
        unit: 'cm',
        data: s1bMeasurementData(),
        source: 'ai_photo',
    );

    $measurement = $service->update($measurement, [
        'data' => [
            'upper_body' => [
                'bust' => 94.0,    // changed
                'waist' => 72.0,   // unchanged
            ],
            'lower_body' => [
                'hips' => 100.0,   // unchanged
            ],
            'vertical' => [
                'full_height' => 170.0,
            ],
        ],
    ]);

    expect($measurement->data_mm['upper_body']['bust'])->toBe(940);
    // ai_baseline_mm stays frozen
    expect($measurement->ai_baseline_mm['upper_body']['bust'])->toBe(914);
    // The diff is sparse - only `bust` changed, so only bust appears
    expect($measurement->manual_overrides_mm)->toEqual([
        'upper_body' => ['bust' => 940],
    ]);
});

it('does not populate manual_overrides_mm when updating a manual row (no baseline)', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'Manual',
        unit: 'cm',
        data: s1bMeasurementData(),
        source: 'manual',
    );

    $measurement = $service->update($measurement, [
        'data' => [
            'upper_body' => ['bust' => 94.0],
        ],
    ]);

    expect($measurement->ai_baseline_mm)->toBeNull();
    // No baseline -> no diff to compute -> stays empty
    expect($measurement->manual_overrides_mm)->toEqual([]);
});

it('wipes every PII column including the canonical mm payload on delete', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI extraction',
        unit: 'cm',
        data: s1bMeasurementData(),
        source: 'ai_photo',
    );

    $service->delete($measurement);

    $row = Measurement::withTrashed()->find($measurement->id);
    expect($row->data_mm)->toEqual([]);
    expect($row->ai_baseline_mm)->toBeNull();
    expect($row->manual_overrides_mm)->toEqual([]);
    expect($row->trashed())->toBeTrue();
});

it('rejects unsupported units with a friendly validation error', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    expect(fn () => $service->create(
        user: $user,
        label: 'Bogus',
        unit: 'feet',
        data: ['upper_body' => ['bust' => 1]],
        source: 'manual',
    ))->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('exposes the new canonical fields via myMeasurements GraphQL query', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $service->create(
        user: $user,
        label: 'AI extraction',
        unit: 'cm',
        data: s1bMeasurementData(),
        source: 'ai_photo',
    );

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            query {
                myMeasurements {
                    id
                    label
                    dataMm
                    aiBaselineMm
                    manualOverridesMm
                    confirmedAt
                    source
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $row = $response->json('data.myMeasurements.0');
    expect($row['dataMm']['upper_body']['bust'])->toBe(914);
    expect($row['aiBaselineMm']['upper_body']['bust'])->toBe(914);
    expect($row['manualOverridesMm'])->toEqual([]);
    expect($row['confirmedAt'])->not->toBeNull();
});
