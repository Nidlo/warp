<?php

declare(strict_types=1);

use App\Models\BlueprintOption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(\Database\Seeders\BlueprintOptionSeeder::class);
    RateLimiter::clear('create-blueprint-option:'.($this->user?->id ?? 'noop'));
});

it('returns all blueprint options structure', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                blueprintOptions {
                    garmentTypes { value label }
                    occasions { value label }
                    designFields
                    garmentFields
                    fabricTypes { value label }
                    measurementFields
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $data = $response->json('data.blueprintOptions');

    expect($data['garmentTypes'])->toBeArray()->not->toBeEmpty();
    expect($data['occasions'])->toBeArray()->not->toBeEmpty();
    expect($data['designFields'])->toBeArray()->not->toBeEmpty();
    expect($data['garmentFields'])->toBeArray()->not->toBeEmpty();
    expect($data['fabricTypes'])->toBeArray()->not->toBeEmpty();
    expect($data['measurementFields'])->toBeArray()->not->toBeEmpty();

    // Verify specific known values
    $garmentValues = collect($data['garmentTypes'])->pluck('value')->all();
    expect($garmentValues)->toContain('dress', 'kaba_and_slit', 'suit_tuxedo');

    // Verify garment fields mapping
    expect($data['garmentFields'])->toHaveKey('dress');
    expect($data['garmentFields']['dress'])->toContain('neckline', 'sleeve_style');
});

it('returns correct garment-to-field mappings', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                blueprintOptions {
                    garmentFields
                }
            }
        ',
    ]);

    $response->assertOk();
    $fields = $response->json('data.blueprintOptions.garmentFields');

    // Suit has different fields than dress
    expect($fields['suit_tuxedo'])->toContain('lapel_style', 'button_count', 'trouser_fit');
    expect($fields['suit_tuxedo'])->not->toContain('neckline');

    // Trousers are simpler
    expect($fields['trousers'])->toContain('trouser_fit', 'length');
    expect($fields['trousers'])->not->toContain('neckline');
});

it('is publicly accessible without auth', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                blueprintOptions {
                    garmentTypes { value }
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.blueprintOptions.garmentTypes'))->not->toBeEmpty();
});

it('excludes inactive options', function () {
    // Deactivate 'dress'
    BlueprintOption::where('category', 'garment_type')
        ->where('value', 'dress')
        ->update(['is_active' => false]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                blueprintOptions {
                    garmentTypes { value }
                }
            }
        ',
    ]);

    $response->assertOk();
    $garmentValues = collect($response->json('data.blueprintOptions.garmentTypes'))
        ->pluck('value')->all();
    expect($garmentValues)->not->toContain('dress');
});

it('excludes pending user-submitted options from public lookup', function () {
    BlueprintOption::create([
        'category' => 'fabric_type',
        'value' => 'kente_strip',
        'label' => 'Kente Strip',
        'is_active' => true,
        'is_pending' => true,
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                blueprintOptions {
                    fabricTypes { value }
                }
            }
        ',
    ]);

    $response->assertOk();
    $fabricValues = collect($response->json('data.blueprintOptions.fabricTypes'))
        ->pluck('value')->all();
    expect($fabricValues)->not->toContain('kente_strip');
});

describe('createBlueprintOption mutation', function () {
    it('rejects unauthenticated calls', function () {
        $response = $this->postJson('/graphql', [
            'query' => '
                mutation {
                    createBlueprintOption(category: "fabric_type", value: "kente_strip", label: "Kente Strip") {
                        value label
                    }
                }
            ',
        ]);

        $response->assertOk();
        expect($response->json('errors'))->not->toBeEmpty();
    });

    it('creates a pending option attributed to the authenticated user', function () {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/graphql', [
            'query' => '
                mutation {
                    createBlueprintOption(category: "fabric_type", value: "ignored", label: "Kente Strip") {
                        value label
                    }
                }
            ',
        ]);

        $response->assertOk();
        $response->assertJsonMissingPath('errors');

        $row = BlueprintOption::query()
            ->where('category', 'fabric_type')
            ->where('value', 'kente_strip')
            ->first();

        expect($row)->not->toBeNull();
        expect($row->label)->toBe('Kente Strip');
        expect($row->is_pending)->toBeTrue();
        expect($row->is_default)->toBeFalse();
        expect($row->created_by_user_id)->toBe($user->id);
    });

    it('rejects unknown categories', function () {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/graphql', [
            'query' => '
                mutation {
                    createBlueprintOption(category: "not_a_real_category", value: "x", label: "Whatever") {
                        value
                    }
                }
            ',
        ]);

        $response->assertOk();
        expect($response->json('errors'))->not->toBeEmpty();
    });

    it('returns the existing row when (category, slug) already exists (dedup)', function () {
        Sanctum::actingAs(User::factory()->create());

        $response1 = $this->postJson('/graphql', [
            'query' => '
                mutation {
                    createBlueprintOption(category: "fabric_type", value: "x", label: "Velvet") {
                        value
                    }
                }
            ',
        ]);
        $response1->assertOk();
        $response1->assertJsonMissingPath('errors');

        $response2 = $this->postJson('/graphql', [
            'query' => '
                mutation {
                    createBlueprintOption(category: "fabric_type", value: "x", label: "Velvet") {
                        value
                    }
                }
            ',
        ]);

        $response2->assertOk();
        $response2->assertJsonMissingPath('errors');

        $count = BlueprintOption::query()
            ->where('category', 'fabric_type')
            ->where('value', 'velvet')
            ->count();
        expect($count)->toBe(1);
    });

    it('enforces a 5-per-day rate limit per user', function () {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        foreach (range(1, 5) as $i) {
            $this->postJson('/graphql', [
                'query' => "
                    mutation {
                        createBlueprintOption(category: \"fabric_type\", value: \"x\", label: \"Sample {$i}\") {
                            value
                        }
                    }
                ",
            ])->assertOk();
        }

        $blocked = $this->postJson('/graphql', [
            'query' => '
                mutation {
                    createBlueprintOption(category: "fabric_type", value: "x", label: "Sixth Try") {
                        value
                    }
                }
            ',
        ]);

        $blocked->assertOk();
        expect($blocked->json('errors'))->not->toBeEmpty();
    });

    it('derives slug server-side from label, ignoring untrusted value', function () {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/graphql', [
            'query' => '
                mutation {
                    createBlueprintOption(category: "fabric_type", value: "; DROP TABLE users;", label: "African Print") {
                        value
                    }
                }
            ',
        ])->assertOk();

        $row = BlueprintOption::query()
            ->where('category', 'fabric_type')
            ->where('label', 'African Print')
            ->first();

        expect($row)->not->toBeNull();
        expect($row->value)->toBe('african_print');
    });
});
