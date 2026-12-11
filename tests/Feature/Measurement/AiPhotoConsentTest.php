<?php

declare(strict_types=1);

use App\Jobs\RunAiMeasurementScan;
use App\Models\AiPhotoConsent;
use App\Models\MeasurementScanJob;
use App\Models\User;
use App\Services\Measurement\AiMeasurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * A body photo reaches the AI measurer only with the user's consent for
 * that scan, and the measurer sees the consent id, never the user's id.
 */
beforeEach(function (): void {
    Storage::fake('local');
    config(['legal.ai_photo_consent_version' => '2026-12-11']);
});

function scanWithConsent(User $user, ?string $consentId): Illuminate\Testing\TestResponse
{
    $operations = [
        'variables' => ['frontImage' => null, 'heightCm' => 170.0, 'consentId' => $consentId],
        'query' => 'mutation ($frontImage: Upload!, $heightCm: Float, $consentId: ID) {
            extractAiMeasurements(frontImage: $frontImage, heightCm: $heightCm, consentId: $consentId) { id }
        }',
    ];

    return test()->actingAs($user)->post('/graphql', [
        'operations' => json_encode($operations),
        'map' => json_encode(['0' => ['variables.frontImage']]),
        '0' => UploadedFile::fake()->image('front.jpg', 640, 480),
    ], ['Content-Type' => 'multipart/form-data']);
}

it('records the consent with the server-side wording version and the IP', function (): void {
    $user = User::factory()->client()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation { grantAiPhotoConsent { id consentVersion } }',
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $consent = AiPhotoConsent::query()->sole();
    expect($consent->user_id)->toBe($user->id)
        ->and($consent->consent_version)->toBe('2026-12-11')
        ->and($consent->ip)->not->toBeNull()
        ->and($response->json('data.grantAiPhotoConsent.consentVersion'))->toBe('2026-12-11');
});

it('links a scan to the user\'s own consent', function (): void {
    Bus::fake();
    $user = User::factory()->client()->create();
    $consent = AiPhotoConsent::query()->create(['user_id' => $user->id, 'consent_version' => 'v']);

    scanWithConsent($user, $consent->id)->assertJsonMissingPath('errors');

    expect(MeasurementScanJob::query()->sole()->ai_photo_consent_id)->toBe($consent->id);
});

it('refuses another user\'s consent', function (): void {
    Bus::fake();
    $user = User::factory()->client()->create();
    $other = AiPhotoConsent::query()->create([
        'user_id' => User::factory()->create()->id,
        'consent_version' => 'v',
    ]);

    $response = scanWithConsent($user, $other->id);

    expect($response->json('errors.0.extensions.validation.consentId'))->not->toBeNull()
        ->and(MeasurementScanJob::query()->count())->toBe(0);
});

it('refuses a consent that already covered a scan', function (): void {
    Bus::fake();
    $user = User::factory()->client()->create();
    $consent = AiPhotoConsent::query()->create(['user_id' => $user->id, 'consent_version' => 'v']);

    scanWithConsent($user, $consent->id)->assertJsonMissingPath('errors');
    $second = scanWithConsent($user, $consent->id);

    expect($second->json('errors.0.extensions.validation.consentId'))->not->toBeNull();
});

it('sends the consent id, never the user id, as the scan subject', function (): void {
    Http::fake(['*/api/v1/measure' => Http::response(['status' => 'success'])]);
    $user = User::factory()->client()->create();
    $consent = AiPhotoConsent::query()->create(['user_id' => $user->id, 'consent_version' => 'v']);
    $job = MeasurementScanJob::factory()->for($user)->create(['ai_photo_consent_id' => $consent->id]);
    Storage::disk('local')->put($job->front_image_path, 'fake-jpeg-bytes');

    (new RunAiMeasurementScan($job->id))->handle(app(AiMeasurementService::class));

    Http::assertSent(fn ($request) => str_contains($request->body(), $consent->id)
        && ! str_contains($request->body(), $user->id));
});

it('sends no subject without consent, so the photo stays off the AI measurer', function (): void {
    Http::fake(['*/api/v1/measure' => Http::response(['status' => 'success'])]);
    $user = User::factory()->client()->create();
    $job = MeasurementScanJob::factory()->for($user)->create();
    Storage::disk('local')->put($job->front_image_path, 'fake-jpeg-bytes');

    (new RunAiMeasurementScan($job->id))->handle(app(AiMeasurementService::class));

    Http::assertSent(fn ($request) => ! str_contains($request->body(), 'subject_id'));
});
