<?php

declare(strict_types=1);

use App\Enums\ScanJobErrorCategory;
use App\Enums\ScanJobStatus;
use App\Events\MeasurementScanCompleted;
use App\Jobs\RunAiMeasurementScan;
use App\Models\MeasurementScanJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
});

/** Submit the multipart GraphQL mutation as a logged-in user. */
function postExtractAiAsync(User $user, ?float $heightCm = 170.0, ?UploadedFile $side = null): \Illuminate\Testing\TestResponse
{
    /** @var \Tests\TestCase $test */
    $test = test();

    $operations = [
        'operationName' => 'ExtractAiMeasurements',
        'variables' => [
            'frontImage' => null,
            'sideImage' => null,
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
    ] + $files, ['Content-Type' => 'multipart/form-data']);
}

it('mutation persists images, creates a queued job row, and dispatches the worker', function () {
    Bus::fake();
    $user = User::factory()->client()->create(['height_cm' => null]);

    $response = postExtractAiAsync($user, heightCm: 175.0);

    $response->assertOk();
    expect($response->json('errors'))->toBeNull();

    $jobId = $response->json('data.extractAiMeasurements.id');
    $status = $response->json('data.extractAiMeasurements.status');
    expect($jobId)->toBeString();
    expect($status)->toBe(ScanJobStatus::Queued->value);

    $job = MeasurementScanJob::query()->find($jobId);
    expect($job)->not->toBeNull();
    expect($job->user_id)->toBe($user->id);
    expect($job->status)->toBe(ScanJobStatus::Queued);
    expect($job->height_cm)->toBe(175);
    expect(Storage::disk('local')->exists($job->front_image_path))->toBeTrue();

    Bus::assertDispatched(RunAiMeasurementScan::class, fn ($dispatched) => $dispatched->scanJobId === $jobId);
});

it('worker job marks the row completed and dispatches the broadcast event on Fitscan success', function () {
    Event::fake([MeasurementScanCompleted::class]);
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'status' => 'success',
            'waist_cm' => ['value_cm' => 82.3, 'confidence' => 0.92, 'source' => 'smpl'],
        ]),
    ]);

    // Drop a real byte at the persisted path so the job's HTTP attach works.
    $user = User::factory()->client()->create();
    $job = MeasurementScanJob::factory()->for($user)->create();
    Storage::disk('local')->put($job->front_image_path, 'fake-jpeg-bytes');

    (new RunAiMeasurementScan($job->id))->handle(app(\App\Services\Measurement\AiMeasurementService::class));

    $fresh = $job->fresh();
    expect($fresh->status)->toBe(ScanJobStatus::Completed);
    expect($fresh->result_data['data']['upper_body']['waist'])->toBe(82.3);
    expect($fresh->completed_at)->not->toBeNull();
    // Expiry shrinks once completed - measurement record takes ownership.
    expect(abs($fresh->expires_at->diffInHours(now())))->toBeLessThan(1);

    Event::assertDispatched(MeasurementScanCompleted::class);
});

it('worker job marks the row failed with upstream_unavailable when Fitscan refuses the connection', function () {
    Event::fake([MeasurementScanCompleted::class]);
    Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('Connection refused'));

    $user = User::factory()->client()->create();
    $job = MeasurementScanJob::factory()->for($user)->create();
    Storage::disk('local')->put($job->front_image_path, 'fake-bytes');

    (new RunAiMeasurementScan($job->id))->handle(app(\App\Services\Measurement\AiMeasurementService::class));

    $fresh = $job->fresh();
    expect($fresh->status)->toBe(ScanJobStatus::Failed);
    expect($fresh->error_category)->toBe(ScanJobErrorCategory::UpstreamUnavailable);
    expect($fresh->error_message)->toContain('unavailable');
    // Failed jobs keep their image retention window (24h) for retry.
    expect(abs($fresh->expires_at->diffInHours(now())))->toBeGreaterThanOrEqual(23);

    Event::assertDispatched(MeasurementScanCompleted::class);
});

it('measurementScanJob query returns the row for the owner, null for everyone else', function () {
    $owner = User::factory()->client()->create();
    $stranger = User::factory()->client()->create();
    $job = MeasurementScanJob::factory()->for($owner)->running()->create();

    $query = 'query Job($id: ID!) { measurementScanJob(id: $id) { id status } }';

    test()->actingAs($owner)
        ->postJson('/graphql', ['query' => $query, 'variables' => ['id' => $job->id]])
        ->assertOk()
        ->assertJsonPath('data.measurementScanJob.id', $job->id)
        ->assertJsonPath('data.measurementScanJob.status', 'running');

    test()->actingAs($stranger)
        ->postJson('/graphql', ['query' => $query, 'variables' => ['id' => $job->id]])
        ->assertOk()
        ->assertJsonPath('data.measurementScanJob', null);
});

it('purge command deletes expired rows + their on-disk images', function () {
    $user = User::factory()->client()->create();

    $expired = MeasurementScanJob::factory()->for($user)->failed()->create([
        'expires_at' => now()->subHour(),
    ]);
    $alive = MeasurementScanJob::factory()->for($user)->create([
        'expires_at' => now()->addHours(12),
    ]);

    Storage::disk('local')->put($expired->front_image_path, 'bytes-1');
    Storage::disk('local')->put($alive->front_image_path, 'bytes-2');

    test()->artisan('scan-jobs:purge-expired')->assertSuccessful();

    expect(MeasurementScanJob::query()->find($expired->id))->toBeNull();
    expect(MeasurementScanJob::query()->find($alive->id))->not->toBeNull();
    expect(Storage::disk('local')->exists($expired->front_image_path))->toBeFalse();
    expect(Storage::disk('local')->exists($alive->front_image_path))->toBeTrue();
});

it('worker job keeps Fitscan\'s retake message and marks the photo rejected', function () {
    Event::fake([MeasurementScanCompleted::class]);
    $user = User::factory()->client()->create();
    $job = MeasurementScanJob::factory()->for($user)->create();
    Storage::disk('local')->put($job->front_image_path, 'fake-bytes');
    Http::fake([
        '*/api/v1/measure' => Http::response([
            'detail' => [
                'code' => 'image_quality',
                'message' => 'Retake the photo: it is too dark, blurry or small.',
            ],
        ], 422),
    ]);

    (new RunAiMeasurementScan($job->id))->handle(app(\App\Services\Measurement\AiMeasurementService::class));

    $fresh = $job->fresh();
    expect($fresh->status)->toBe(ScanJobStatus::ImageRejected);
    expect($fresh->error_category)->toBe(ScanJobErrorCategory::ImageQuality);
    expect($fresh->error_message)->toBe('Retake the photo: it is too dark, blurry or small.');
});

it('worker job does not show the body of an unexplained Fitscan error', function () {
    Event::fake([MeasurementScanCompleted::class]);
    $user = User::factory()->client()->create();
    $job = MeasurementScanJob::factory()->for($user)->create();
    Storage::disk('local')->put($job->front_image_path, 'fake-bytes');
    Http::fake(['*/api/v1/measure' => Http::response(['detail' => 'Traceback ...'], 500)]);

    (new RunAiMeasurementScan($job->id))->handle(app(\App\Services\Measurement\AiMeasurementService::class));

    expect($job->fresh()->error_category)->toBe(ScanJobErrorCategory::UpstreamError);
    expect($job->fresh()->error_message)->not->toContain('Traceback');
});
