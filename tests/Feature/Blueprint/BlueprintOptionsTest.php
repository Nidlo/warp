<?php

declare(strict_types=1);

use App\Models\BlueprintGarmentField;
use App\Models\BlueprintOption;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(\Database\Seeders\BlueprintOptionSeeder::class);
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
