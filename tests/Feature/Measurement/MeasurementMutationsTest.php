<?php

declare(strict_types=1);

use App\Models\Measurement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function validMeasurementData(): array
{
    return [
        'upper_body' => [
            'shoulder' => 42.5,
            'bust' => 90.0,
            'waist' => 72.0,
            'neck' => 36.0,
        ],
        'lower_body' => [
            'hips' => 95.0,
            'inseam' => 78.0,
        ],
        'vertical' => [
            'full_height' => 170.0,
        ],
    ];
}

// --- CreateMeasurement ---

it('creates a measurement profile', function () {
    $user = User::factory()->client()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) {
                    id
                    label
                    dataMm
                    source
                    isDefault
                }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'My Body',
                'data' => validMeasurementData(),
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $data = $response->json('data.createMeasurement');
    expect($data['label'])->toBe('My Body');
    // Server converted the cm input to canonical mm - 90.0cm bust -> 900mm.
    expect($data['dataMm']['upper_body']['bust'])->toBe(900);
    expect($data['source'])->toBe('manual');
    expect($data['isDefault'])->toBeTrue(); // First profile auto-set as default
});

it('auto-sets first measurement as default', function () {
    $user = User::factory()->client()->create();
    Measurement::factory()->default()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) {
                    id
                    isDefault
                }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'Second Profile',
                'data' => validMeasurementData(),
            ],
        ],
    ]);

    $response->assertOk();
    // Second profile should NOT be default
    expect($response->json('data.createMeasurement.isDefault'))->toBeFalse();
});

it('validates measurement data structure', function () {
    $user = User::factory()->client()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) {
                    id
                }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'Bad Data',
                'data' => [
                    'unknown_section' => ['foo' => 42],
                ],
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('rejects more than 10 measurement profiles', function () {
    $user = User::factory()->client()->create();
    Measurement::factory()->count(10)->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) {
                    id
                }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'Eleventh',
                'data' => validMeasurementData(),
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

// --- UpdateMeasurement ---

it('updates a measurement profile', function () {
    $user = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $user->id, 'label' => 'Old Label']);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($id: ID!, $input: UpdateMeasurementInput!) {
                updateMeasurement(id: $id, input: $input) {
                    id
                    label
                }
            }
        ',
        'variables' => [
            'id' => $measurement->id,
            'input' => [
                'label' => 'New Label',
                // `unit` without `data` is a no-op post-S1c (storage is mm).
                'unit' => 'inches',
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.updateMeasurement.label'))->toBe('New Label');
});

it('rejects update from non-owner', function () {
    $owner = User::factory()->client()->create();
    $other = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $owner->id]);

    $response = $this->actingAs($other, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($id: ID!, $input: UpdateMeasurementInput!) {
                updateMeasurement(id: $id, input: $input) {
                    id
                }
            }
        ',
        'variables' => [
            'id' => $measurement->id,
            'input' => ['label' => 'Hacked'],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('partial-updates only the keys that were sent (BE-MEAS-04)', function () {
    $user = User::factory()->client()->create();
    $measurement = Measurement::factory()->create([
        'user_id' => $user->id,
        'label' => 'Original',
    ]);
    $originalDataMm = $measurement->data_mm;

    // Update only label - values must survive untouched. (Unit-only updates
    // are a no-op post-S1c; values stay in canonical mm.)
    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($id: ID!, $input: UpdateMeasurementInput!) {
                updateMeasurement(id: $id, input: $input) {
                    id label dataMm
                }
            }
        ',
        'variables' => [
            'id' => $measurement->id,
            'input' => ['label' => 'Renamed'],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.updateMeasurement.label'))->toBe('Renamed');
    expect($response->json('data.updateMeasurement.dataMm'))->toEqual($originalDataMm);
});

it('refuses an explicit null on a not-null column (BE-MEAS-04 / BE-H9)', function () {
    // The legacy `array_filter` silently dropped null patches, masking what
    // would otherwise be a 500 from the NOT-NULL constraint. We now reject
    // the input cleanly with a friendly validation error.
    $user = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($id: ID!, $input: UpdateMeasurementInput!) {
                updateMeasurement(id: $id, input: $input) { id label }
            }
        ',
        'variables' => [
            'id' => $measurement->id,
            'input' => ['label' => null],
        ],
    ]);

    $response->assertOk();
    $errors = $response->json('errors');
    expect($errors)->not->toBeEmpty();
    expect(collect($errors)->pluck('message')->first())
        ->toContain('cannot be set to null');

    // The original label is unchanged.
    expect($measurement->fresh()->label)->toBe($measurement->label);
});

it('re-validates `data` when the patch includes it', function () {
    $user = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($id: ID!, $input: UpdateMeasurementInput!) {
                updateMeasurement(id: $id, input: $input) { id }
            }
        ',
        'variables' => [
            'id' => $measurement->id,
            'input' => [
                // Invalid: top-level keys must match the section taxonomy.
                'data' => ['not_a_real_section' => ['shoulder' => 45.0]],
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeEmpty();
});

// --- DeleteMeasurement ---

it('soft-deletes a measurement and reassigns default', function () {
    $user = User::factory()->client()->create();
    $m1 = Measurement::factory()->default()->create(['user_id' => $user->id]);
    $m2 = Measurement::factory()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($id: ID!) {
                deleteMeasurement(id: $id)
            }
        ',
        'variables' => ['id' => $m1->id],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.deleteMeasurement'))->toBeTrue();

    // m1 soft-deleted
    expect(Measurement::find($m1->id))->toBeNull();
    expect(Measurement::withTrashed()->find($m1->id))->not->toBeNull();

    // m2 should now be default
    $m2->refresh();
    expect($m2->is_default)->toBeTrue();
});

it('purges body-data PII on delete (right-to-be-forgotten - BE-MEAS-07)', function () {
    $user = User::factory()->client()->create();
    $m = Measurement::factory()->create([
        'user_id' => $user->id,
        'label' => 'My Body',
        'data_mm' => [
            'upper_body' => ['shoulder' => 452, 'bust' => 965, 'waist' => 823],
            'lower_body' => ['hips' => 987, 'thigh' => 554],
        ],
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($id: ID!) { deleteMeasurement(id: $id) }',
        'variables' => ['id' => $m->id],
    ])->assertOk();

    // The row still exists in `withTrashed()` (soft-delete keeps it for FK
    // integrity with orders.measurement_id), BUT the PII has been wiped:
    //   - `data_mm` is now an empty array - none of the original numbers survive
    //   - `label` is replaced with `[deleted]` so admin row dumps don't
    //     leak a name like "Wedding Day Dress 2026" either.
    $trashed = Measurement::withTrashed()->find($m->id);
    expect($trashed)->not->toBeNull();
    expect($trashed->data_mm)->toBe([]);
    expect($trashed->label)->toBe('[deleted]');
    expect($trashed->deleted_at)->not->toBeNull();
});

// --- SetDefaultMeasurement ---

it('sets a measurement as default and unsets others', function () {
    $user = User::factory()->client()->create();
    $m1 = Measurement::factory()->default()->create(['user_id' => $user->id]);
    $m2 = Measurement::factory()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($id: ID!) {
                setDefaultMeasurement(id: $id) {
                    id
                    isDefault
                }
            }
        ',
        'variables' => ['id' => $m2->id],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.setDefaultMeasurement.isDefault'))->toBeTrue();

    $m1->refresh();
    expect($m1->is_default)->toBeFalse();
});

// --- MyMeasurements ---

it('lists only own measurements', function () {
    $user = User::factory()->client()->create();
    $other = User::factory()->client()->create();
    Measurement::factory()->count(3)->create(['user_id' => $user->id]);
    Measurement::factory()->count(2)->create(['user_id' => $other->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            query {
                myMeasurements {
                    id
                    label
                    isDefault
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.myMeasurements'))->toHaveCount(3);
});

// --- Auth guards ---

it('requires auth for measurement mutations', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) {
                    id
                }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'Test',
                'data' => validMeasurementData(),
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('requires auth for myMeasurements query', function () {
    $response = $this->postJson('/graphql', [
        'query' => '{ myMeasurements { id } }',
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});
