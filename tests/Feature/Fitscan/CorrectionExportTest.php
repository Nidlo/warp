<?php

declare(strict_types=1);

use App\Models\Measurement;
use App\Models\User;
use App\Services\Fitscan\CorrectionExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Disk fake so the JSONL files don't pollute storage/app/private.
    Storage::fake('local');
    config(['measurements.local_disk' => 'local']);
});

/**
 * Helper , seed an AI-extracted measurement with a baseline + final.
 * `manual_overrides_mm` is computed from the diff so the same fixture
 * exercises both the corrected + un-corrected branches of the view.
 */
function seedAiMeasurement(
    User $user,
    array $aiBaseline,
    array $finalData,
    ?string $photoDisk = null,
    ?string $photoPublicId = null,
    ?array $landmarks = null,
): Measurement {
    $overrides = [];
    foreach ($finalData as $section => $fields) {
        foreach ($fields as $field => $value) {
            $aiValue = $aiBaseline[$section][$field] ?? null;
            if ($value !== $aiValue) {
                $overrides[$section][$field] = $value;
            }
        }
    }

    $measurement = $user->measurements()->create([
        'label' => 'Test',
        'data_mm' => $finalData,
        'manual_overrides_mm' => $overrides,
        'landmarks_normalized' => $landmarks,
        'photo_disk' => $photoDisk,
        'photo_public_id' => $photoPublicId,
        'source' => 'ai_photo',
        'is_default' => false,
        'confirmed_at' => now(),
    ]);
    // ai_baseline_mm bypasses fillable , assign via the property accessor.
    $measurement->ai_baseline_mm = $aiBaseline;
    $measurement->save();

    return $measurement;
}

it('explodeRows produces per-field training examples with the right deltas', function () {
    $user = User::factory()->client()->create();
    $measurement = seedAiMeasurement(
        $user,
        aiBaseline: ['upper_body' => ['bust' => 920, 'waist' => 720]],
        finalData: ['upper_body' => ['bust' => 905, 'waist' => 720]],
    );

    $rows = collect(app(CorrectionExportService::class)->explodeRows($measurement))
        ->sortBy('field')
        ->values();

    expect($rows)->toHaveCount(2);

    $bust = $rows->firstWhere('field', 'bust');
    expect($bust->ai_value_mm)->toBe(920);
    expect($bust->final_value_mm)->toBe(905);
    expect($bust->delta_mm)->toBe(-15);
    expect($bust->was_corrected)->toBeTrue();

    $waist = $rows->firstWhere('field', 'waist');
    expect($waist->ai_value_mm)->toBe(720);
    expect($waist->final_value_mm)->toBe(720);
    expect($waist->delta_mm)->toBe(0);
    // Un-corrected rows are still valid training signal (evidence the
    // AI was right) so the service emits them too; was_corrected
    // distinguishes the two cases for downstream weighting.
    expect($waist->was_corrected)->toBeFalse();
});

it('export skips manual measurements (no AI baseline to correct)', function () {
    $user = User::factory()->client()->create();
    $user->measurements()->create([
        'label' => 'Manual entry',
        'data_mm' => ['upper_body' => ['bust' => 900]],
        'manual_overrides_mm' => [],
        'source' => 'manual',
        'is_default' => false,
        'confirmed_at' => now(),
    ]);

    $result = app(CorrectionExportService::class)->export();
    expect($result['rows'])->toBe(0);
});

it('export skips soft-deleted measurements (RTBF privacy)', function () {
    $user = User::factory()->client()->create();
    $measurement = seedAiMeasurement(
        $user,
        aiBaseline: ['upper_body' => ['bust' => 920]],
        finalData: ['upper_body' => ['bust' => 905]],
    );
    $measurement->delete();  // soft delete

    $result = app(CorrectionExportService::class)->export();
    expect($result['rows'])->toBe(0);
});

it('export writes one JSONL line per row with the documented schema', function () {
    $user = User::factory()->client()->create();
    seedAiMeasurement(
        $user,
        aiBaseline: ['upper_body' => ['bust' => 920]],
        finalData: ['upper_body' => ['bust' => 905]],
        photoDisk: 'local',
        photoPublicId: 'measurements/abc.jpg',
        landmarks: [
            'left_shoulder' => ['x' => 0.35, 'y' => 0.21, 'visibility' => 0.92],
        ],
    );

    $service = app(CorrectionExportService::class);
    $result = $service->export();

    expect($result['rows'])->toBe(1);
    expect($result['path'])->toStartWith('fitscan-training/');

    $contents = Storage::disk('local')->get($result['path']);
    $lines = array_values(array_filter(explode("\n", $contents)));
    expect($lines)->toHaveCount(1);

    $payload = json_decode($lines[0], true);
    expect($payload['section'])->toBe('upper_body');
    expect($payload['field'])->toBe('bust');
    expect($payload['ai_value_mm'])->toBe(920);
    expect($payload['final_value_mm'])->toBe(905);
    expect($payload['delta_mm'])->toBe(-15);
    expect($payload['was_corrected'])->toBeTrue();
    expect($payload['photo_disk'])->toBe('local');
    expect($payload['photo_public_id'])->toBe('measurements/abc.jpg');
    expect($payload['landmarks']['left_shoulder']['x'])->toBe(0.35);
    // user_id is hashed , never appears verbatim
    expect($payload)->not->toHaveKey('user_id');
    expect($payload['subject_anon'])->toBeString();
    expect(strlen($payload['subject_anon']))->toBe(16);
});

it('subject_anon is stable across runs for the same user', function () {
    // Stratified train/test splits depend on grouping a user's
    // measurements together. Same user_id MUST produce the same hash.
    $service = app(CorrectionExportService::class);
    $hash1 = $service->anonymiseSubject('019e0250-aaaa-bbbb-cccc-000000000001');
    $hash2 = $service->anonymiseSubject('019e0250-aaaa-bbbb-cccc-000000000001');
    $hash3 = $service->anonymiseSubject('019e0250-aaaa-bbbb-cccc-000000000002');

    expect($hash1)->toBe($hash2);
    expect($hash1)->not->toBe($hash3);
});

it('--since flag filters to rows confirmed at or after the cutoff', function () {
    $user = User::factory()->client()->create();
    $old = seedAiMeasurement(
        $user,
        aiBaseline: ['upper_body' => ['bust' => 920]],
        finalData: ['upper_body' => ['bust' => 905]],
    );
    $old->update(['confirmed_at' => now()->subDays(10)]);

    $fresh = seedAiMeasurement(
        $user,
        aiBaseline: ['upper_body' => ['waist' => 720]],
        finalData: ['upper_body' => ['waist' => 715]],
    );
    $fresh->update(['confirmed_at' => now()]);

    $this->artisan('fitscan:export-corrections', [
        '--since' => now()->subDays(3)->format('Y-m-d'),
    ])->assertSuccessful();

    // Find the 'since-' export file (the artisan command names it
    // differently from a full dump).
    $files = Storage::disk('local')->files('fitscan-training');
    $sinceFile = collect($files)->first(fn ($f) => str_contains($f, 'since-'));
    expect($sinceFile)->not->toBeNull();

    $contents = Storage::disk('local')->get($sinceFile);
    $lines = array_values(array_filter(explode("\n", $contents)));
    // Only the fresh measurement falls inside the window.
    expect($lines)->toHaveCount(1);
    $payload = json_decode($lines[0], true);
    expect($payload['field'])->toBe('waist');
});

it('--since rejects an invalid date with a friendly error', function () {
    $this->artisan('fitscan:export-corrections', [
        '--since' => 'not-a-date',
    ])
        ->expectsOutputToContain('Invalid --since date')
        ->assertFailed();
});

it('artisan command produces a non-empty file even with zero rows', function () {
    // Operators reading "Exported 0 rows" should still get a discoverable
    // empty artifact rather than a missing file , makes the export
    // observable in the storage dir even on a fresh DB.
    $this->artisan('fitscan:export-corrections')->assertSuccessful();

    $files = Storage::disk('local')->files('fitscan-training');
    expect($files)->toHaveCount(1);

    $contents = Storage::disk('local')->get($files[0]);
    expect($contents)->toBe('');
});

// ──────────── Retention sweep (FitscanPurgeCorrectionExports) ────────────

it('purge removes JSONL files older than the retention window', function () {
    $disk = Storage::disk('local');
    $disk->put('fitscan-training/old-export.jsonl', 'old data');
    $disk->put('fitscan-training/fresh-export.jsonl', 'fresh data');

    // Backdate the "old" file's mtime past the cutoff. Storage::fake
    // sits on top of a real Flysystem-Local, so touching the file
    // works.
    $oldPath = $disk->path('fitscan-training/old-export.jsonl');
    touch($oldPath, time() - (100 * 24 * 3600));

    $service = app(\App\Services\Fitscan\CorrectionExportService::class);
    $removed = $service->purgeOlderThan(90);

    expect($removed)->toBe(1);
    expect($disk->exists('fitscan-training/old-export.jsonl'))->toBeFalse();
    expect($disk->exists('fitscan-training/fresh-export.jsonl'))->toBeTrue();
});

it('purge ignores non-JSONL files (defence in depth)', function () {
    // Anything that ends up in the directory that isn't a JSONL
    // export , README, sentinel, accidentally-committed sample ,
    // must NOT be deleted by the sweep.
    $disk = Storage::disk('local');
    $disk->put('fitscan-training/README.md', 'docs');
    $disk->put('fitscan-training/sample.txt', 'sample');

    $oldReadmePath = $disk->path('fitscan-training/README.md');
    touch($oldReadmePath, time() - (200 * 24 * 3600));

    $service = app(\App\Services\Fitscan\CorrectionExportService::class);
    $removed = $service->purgeOlderThan(90);

    expect($removed)->toBe(0);
    expect($disk->exists('fitscan-training/README.md'))->toBeTrue();
});

it('purge rejects retention < 1 day', function () {
    $service = app(\App\Services\Fitscan\CorrectionExportService::class);

    expect(fn () => $service->purgeOlderThan(0))
        ->toThrow(\InvalidArgumentException::class);
});

it('artisan purge command honours --days', function () {
    $disk = Storage::disk('local');
    $disk->put('fitscan-training/two-week-old.jsonl', 'data');

    $path = $disk->path('fitscan-training/two-week-old.jsonl');
    touch($path, time() - (15 * 24 * 3600));

    // Default --days=90 keeps it
    $this->artisan('fitscan:purge-correction-exports')->assertSuccessful();
    expect($disk->exists('fitscan-training/two-week-old.jsonl'))->toBeTrue();

    // --days=10 sweeps it
    $this->artisan('fitscan:purge-correction-exports', ['--days' => 10])
        ->expectsOutputToContain('Purged 1 export file')
        ->assertSuccessful();
    expect($disk->exists('fitscan-training/two-week-old.jsonl'))->toBeFalse();
});

it('artisan purge command rejects --days < 1', function () {
    $this->artisan('fitscan:purge-correction-exports', ['--days' => 0])
        ->expectsOutputToContain('--days must be >= 1')
        ->assertFailed();
});
