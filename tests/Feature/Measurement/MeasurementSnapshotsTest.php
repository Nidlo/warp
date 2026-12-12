<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Measurement\MeasurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function s4MeasurementData(): array
{
    return [
        'upper_body' => ['bust' => 91.4, 'waist' => 72.0],
        'lower_body' => ['hips' => 100.0],
    ];
}

it('records an ai_extraction snapshot when an AI measurement is created', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan',
        unit: 'cm',
        data: s4MeasurementData(),
        source: 'ai_photo',
    );

    expect($measurement->snapshots)->toHaveCount(1);
    $first = $measurement->snapshots->first();
    expect($first->source_kind)->toBe('ai_extraction');
    expect($first->data_mm['upper_body']['bust'])->toBe(914);
});

it('records a manual_entry snapshot when a manual measurement is created', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'Manual',
        unit: 'cm',
        data: s4MeasurementData(),
        source: 'manual',
    );

    $first = $measurement->snapshots->first();
    expect($first->source_kind)->toBe('manual_entry');
});

it('records a manual_override snapshot when an AI row is updated', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan',
        unit: 'cm',
        data: s4MeasurementData(),
        source: 'ai_photo',
    );
    $service->update($measurement, [
        'data' => array_replace_recursive(s4MeasurementData(), [
            'upper_body' => ['bust' => 95.0],
        ]),
    ]);

    $snapshots = $measurement->fresh()->snapshots;
    expect($snapshots)->toHaveCount(2);
    expect($snapshots->first()->source_kind)->toBe('manual_override');
});

it('records a reset_to_baseline snapshot when reset is invoked', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan',
        unit: 'cm',
        data: s4MeasurementData(),
        source: 'ai_photo',
    );
    $service->update($measurement, [
        'data' => array_replace_recursive(s4MeasurementData(), [
            'upper_body' => ['bust' => 95.0],
        ]),
    ]);
    $service->resetFieldToBaseline($measurement->fresh(), 'upper_body', 'bust');

    $snapshots = $measurement->fresh()->snapshots;
    expect($snapshots)->toHaveCount(3);
    expect($snapshots->first()->source_kind)->toBe('reset_to_baseline');
});

it('does not snapshot a label-only edit', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'First',
        unit: 'cm',
        data: s4MeasurementData(),
        source: 'manual',
    );
    $service->update($measurement, ['label' => 'Renamed']);

    expect($measurement->fresh()->snapshots)->toHaveCount(1);
});

// ───────────────────────── applyRescan branches ─────────────────────────

it('applyRescan applies auto-tier changes silently and prompts only on >= 13mm', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4, 'waist' => 72.0]],
        source: 'ai_photo',
    );

    // Re-scan: bust drifts 0.5cm (auto), waist drifts 2.5cm (prompt)
    $result = $service->applyRescan(
        measurement: $measurement,
        proposedData: ['upper_body' => ['bust' => 91.9, 'waist' => 74.5]],
        unit: 'cm',
        confirmedFields: [], // no prompt confirmations
    );

    // bust auto-applied
    expect($result['measurement']->data_mm['upper_body']['bust'])->toBe(919);
    // waist NOT auto-applied (still 720)
    expect($result['measurement']->data_mm['upper_body']['waist'])->toBe(720);
    expect($result['applied'])->toEqual([
        ['section' => 'upper_body', 'field' => 'bust'],
    ]);
    // waist surfaces as a prompt-tier delta but isn't in `applied`
    $tiers = collect($result['deltas'])->pluck('tier')->all();
    expect($tiers)->toContain('prompt');
});

it('applyRescan applies prompt-tier changes only when confirmed', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan',
        unit: 'cm',
        data: ['upper_body' => ['waist' => 72.0]],
        source: 'ai_photo',
    );

    $result = $service->applyRescan(
        measurement: $measurement,
        proposedData: ['upper_body' => ['waist' => 74.5]], // 25mm = prompt
        unit: 'cm',
        confirmedFields: [['section' => 'upper_body', 'field' => 'waist']],
    );

    expect($result['measurement']->data_mm['upper_body']['waist'])->toBe(745);
    expect($result['applied'])->toEqual([
        ['section' => 'upper_body', 'field' => 'waist'],
    ]);
});

it('applyRescan never applies reject-tier changes even with confirmation', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4]],
        source: 'ai_photo',
    );

    // 8cm jump = 80mm = reject
    $result = $service->applyRescan(
        measurement: $measurement,
        proposedData: ['upper_body' => ['bust' => 99.4]],
        unit: 'cm',
        confirmedFields: [['section' => 'upper_body', 'field' => 'bust']],
    );

    // Even though it was "confirmed", reject-tier never applies
    expect($result['measurement']->data_mm['upper_body']['bust'])->toBe(914);
    expect($result['applied'])->toEqual([]);
    expect($result['rejected'])->toEqual([
        ['section' => 'upper_body', 'field' => 'bust'],
    ]);
});

it('applyRescan records a rescan_applied snapshot when at least one field is applied', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4]],
        source: 'ai_photo',
    );

    $service->applyRescan(
        measurement: $measurement,
        proposedData: ['upper_body' => ['bust' => 91.9]],  // auto-tier
        unit: 'cm',
    );

    $snapshots = $measurement->fresh()->snapshots;
    expect($snapshots)->toHaveCount(2);
    expect($snapshots->first()->source_kind)->toBe('rescan_applied');
});

it('applyRescan does not snapshot when nothing actually applied', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4]],
        source: 'ai_photo',
    );

    // Identical re-scan: no deltas at all
    $service->applyRescan(
        measurement: $measurement,
        proposedData: ['upper_body' => ['bust' => 91.4]],
        unit: 'cm',
    );

    expect($measurement->fresh()->snapshots)->toHaveCount(1);
});

// ───────────────────────── GraphQL surface ─────────────────────────

it('exposes measurementHistory query', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan',
        unit: 'cm',
        data: s4MeasurementData(),
        source: 'ai_photo',
    );

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($id: ID!) {
                measurementHistory(measurementId: $id) {
                    id
                    sourceKind
                    dataMm
                    recordedAt
                }
            }
        ',
        'variables' => ['id' => $measurement->id],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $rows = $response->json('data.measurementHistory');
    expect($rows)->toHaveCount(1);
    expect($rows[0]['sourceKind'])->toBe('ai_extraction');
});

it('rejects measurementHistory access for a non-owner', function () {
    $owner = User::factory()->client()->create();
    $intruder = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $owner,
        label: 'AI scan',
        unit: 'cm',
        data: s4MeasurementData(),
        source: 'ai_photo',
    );

    $response = $this->actingAs($intruder, 'sanctum')->postJson('/graphql', [
        'query' => 'query ($id: ID!) { measurementHistory(measurementId: $id) { id } }',
        'variables' => ['id' => $measurement->id],
    ]);

    expect($response->json('errors'))->not->toBeNull();
});

it('exposes applyMeasurementRescan mutation with full delta breakdown', function () {
    $user = User::factory()->client()->create();
    $service = app(MeasurementService::class);

    $measurement = $service->create(
        user: $user,
        label: 'AI scan',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4, 'waist' => 72.0]],
        source: 'ai_photo',
    );

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($id: ID!, $input: ApplyRescanInput!) {
                applyMeasurementRescan(id: $id, input: $input) {
                    measurement { id dataMm }
                    deltas { section field baselineMm proposedMm deltaMm tier }
                    applied { section field }
                    rejected { section field }
                }
            }
        ',
        'variables' => [
            'id' => $measurement->id,
            'input' => [
                'data' => ['upper_body' => ['bust' => 91.9]], // auto-tier
                'unit' => 'cm',
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $payload = $response->json('data.applyMeasurementRescan');
    expect($payload['applied'])->toEqual([
        ['section' => 'upper_body', 'field' => 'bust'],
    ]);
    expect($payload['deltas'][0]['tier'])->toBe('auto');
});

it('applies a rescan sent without a unit as centimetres', function () {
    $user = User::factory()->client()->create();
    $measurement = app(MeasurementService::class)->create(
        user: $user,
        label: 'AI scan',
        unit: 'cm',
        data: ['upper_body' => ['bust' => 91.4, 'waist' => 72.0]],
        source: 'ai_photo',
    );

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($id: ID!, $input: ApplyRescanInput!) { applyMeasurementRescan(id: $id, input: $input) { applied { section field } } }',
        'variables' => [
            'id' => $measurement->id,
            'input' => ['data' => ['upper_body' => ['bust' => 91.9]]],
        ],
    ]);

    $response->assertJsonMissingPath('errors');
    expect($measurement->fresh()->data_mm['upper_body']['bust'])->toBe(919);
});
