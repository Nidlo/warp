<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Measurement\MeasurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function s2MeasurementData(): array
{
    return [
        'upper_body' => [
            'bust' => 91.4,
            'waist' => 72.0,
        ],
        'lower_body' => [
            'hips' => 100.0,
        ],
    ];
}

it('snaps an overridden field back to the AI baseline', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI extraction',
        unit: 'cm',
        data: s2MeasurementData(),
        source: 'ai_photo',
    );

    // Designer overrides bust from 91.4cm to 94.0cm
    $service->update($measurement, [
        'data' => array_replace_recursive(s2MeasurementData(), [
            'upper_body' => ['bust' => 94.0],
        ]),
    ]);

    $measurement->refresh();
    expect($measurement->data_mm['upper_body']['bust'])->toBe(940);
    expect($measurement->manual_overrides_mm['upper_body']['bust'])->toBe(940);

    // Reset bust -> snap back to baseline
    $reset = $service->resetFieldToBaseline($measurement, 'upper_body', 'bust');

    expect($reset->data_mm['upper_body']['bust'])->toBe(914);
    expect($reset->ai_baseline_mm['upper_body']['bust'])->toBe(914);
    expect($reset->manual_overrides_mm)->toEqual([]);
    expect($reset->confirmed_at)->not->toBeNull();
});

it('keeps other overrides untouched when resetting a single field', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI extraction',
        unit: 'cm',
        data: s2MeasurementData(),
        source: 'ai_photo',
    );

    // Override TWO fields
    $service->update($measurement, [
        'data' => [
            'upper_body' => ['bust' => 94.0, 'waist' => 75.0],
            'lower_body' => ['hips' => 100.0],
        ],
    ]);

    $measurement->refresh();
    expect($measurement->manual_overrides_mm)->toEqual([
        'upper_body' => ['bust' => 940, 'waist' => 750],
    ]);

    // Reset only bust
    $reset = $service->resetFieldToBaseline($measurement, 'upper_body', 'bust');

    expect($reset->data_mm['upper_body']['bust'])->toBe(914);
    expect($reset->data_mm['upper_body']['waist'])->toBe(750);
    expect($reset->manual_overrides_mm)->toEqual([
        'upper_body' => ['waist' => 750],
    ]);
});

it('rejects reset on a manual measurement without a baseline', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'Manual',
        unit: 'cm',
        data: s2MeasurementData(),
        source: 'manual',
    );

    expect(fn () => $service->resetFieldToBaseline($measurement, 'upper_body', 'bust'))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('exposes the resetMeasurementField mutation via GraphQL', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI extraction',
        unit: 'cm',
        data: s2MeasurementData(),
        source: 'ai_photo',
    );
    $service->update($measurement, [
        'data' => array_replace_recursive(s2MeasurementData(), [
            'upper_body' => ['bust' => 94.0],
        ]),
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($id: ID!, $section: String!, $field: String!) {
                resetMeasurementField(id: $id, section: $section, field: $field) {
                    id
                    dataMm
                    manualOverridesMm
                }
            }
        ',
        'variables' => [
            'id' => $measurement->id,
            'section' => 'upper_body',
            'field' => 'bust',
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $row = $response->json('data.resetMeasurementField');
    expect($row['dataMm']['upper_body']['bust'])->toBe(914);
    expect($row['manualOverridesMm'])->toEqual([]);
});

it('rejects a reset on a measurement the caller does not own', function () {
    $owner = User::factory()->client()->create();
    $intruder = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $owner,
        label: 'AI extraction',
        unit: 'cm',
        data: s2MeasurementData(),
        source: 'ai_photo',
    );

    $response = $this->actingAs($intruder, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($id: ID!, $section: String!, $field: String!) {
                resetMeasurementField(id: $id, section: $section, field: $field) {
                    id
                }
            }
        ',
        'variables' => [
            'id' => $measurement->id,
            'section' => 'upper_body',
            'field' => 'bust',
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});
