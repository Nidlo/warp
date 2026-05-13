<?php

declare(strict_types=1);

use App\Jobs\RunAiMeasurementScan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    // Sprint 33a: the mutation is now a dispatcher — fake the queue so
    // tests don't actually call Fitscan.
    Bus::fake();
});

/** Submit the multipart GraphQL mutation as a logged-in user. */
function postExtractAi(User $user, ?float $heightCm, ?UploadedFile $side = null): \Illuminate\Testing\TestResponse
{
    /** @var \Tests\TestCase $test */
    $test = test();

    $operations = [
        'operationName' => 'ExtractAiMeasurements',
        'variables' => [
            'frontImage' => null,
            'sideImage' => $side === null ? null : null,
        ] + ($heightCm === null ? [] : ['heightCm' => $heightCm]),
        'query' => 'mutation ExtractAiMeasurements($frontImage: Upload!, $sideImage: Upload, $heightCm: Float) {
            extractAiMeasurements(frontImage: $frontImage, sideImage: $sideImage, heightCm: $heightCm) {
                id
                status
            }
        }',
    ];

    $map = ['0' => ['variables.frontImage']];
    $files = ['0' => UploadedFile::fake()->image('front.jpg', 640, 480)];
    if ($side !== null) {
        $map['1'] = ['variables.sideImage'];
        $files['1'] = $side;
    }

    return $test->actingAs($user)->post('/graphql', [
        'operations' => json_encode($operations),
        'map' => json_encode($map),
    ] + $files, [
        'Content-Type' => 'multipart/form-data',
    ]);
}

it('uses the supplied heightCm and persists it on the user', function () {
    $user = User::factory()->client()->create(['height_cm' => null]);

    $response = postExtractAi($user, heightCm: 175.5);

    $response->assertOk();
    expect($response->json('errors'))->toBeNull();
    expect($response->json('data.extractAiMeasurements.status'))->toBe('queued');

    expect($user->fresh()->height_cm)->toBe(176); // rounded to whole cm

    Bus::assertDispatched(RunAiMeasurementScan::class);
});

it('falls back to the user stored height when the arg is omitted', function () {
    $user = User::factory()->client()->create(['height_cm' => 172]);

    $response = postExtractAi($user, heightCm: null);

    $response->assertOk();
    expect($response->json('errors'))->toBeNull();
    expect($response->json('data.extractAiMeasurements.status'))->toBe('queued');

    Bus::assertDispatched(RunAiMeasurementScan::class);
});

it('errors with a friendly message when neither arg nor stored height exists', function () {
    $user = User::factory()->client()->create(['height_cm' => null]);

    $response = postExtractAi($user, heightCm: null);

    $response->assertOk();
    $errors = $response->json('errors');
    expect($errors)->not->toBeNull();
    expect($errors[0]['extensions']['validation']['heightCm'][0])
        ->toContain('your height');

    Bus::assertNotDispatched(RunAiMeasurementScan::class);
});

it('rejects heights outside the plausible 50-250 cm band', function () {
    $user = User::factory()->client()->create(['height_cm' => null]);

    $response = postExtractAi($user, heightCm: 30.0);

    $response->assertOk();
    expect($response->json('errors.0.extensions.validation.heightCm.0'))
        ->toContain('between 50 and 250');

    // Out-of-range submission must not poison the stored value or dispatch.
    expect($user->fresh()->height_cm)->toBeNull();
    Bus::assertNotDispatched(RunAiMeasurementScan::class);
});

it('updates the stored height when the user corrects a previous value', function () {
    $user = User::factory()->client()->create(['height_cm' => 170]);

    postExtractAi($user, heightCm: 178.0);

    expect($user->fresh()->height_cm)->toBe(178);
});

it('does not re-persist when the rounded supplied height matches the stored value', function () {
    // Soft optimisation: re-typing the same height should not bump
    // updated_at via a no-op save.
    $user = User::factory()->client()->create(['height_cm' => 175]);
    $originalUpdatedAt = $user->updated_at;

    sleep(1); // force a clock tick so any save() would shift updated_at

    postExtractAi($user, heightCm: 175.0);

    expect($user->fresh()->updated_at->equalTo($originalUpdatedAt))->toBeTrue();
});
