<?php

declare(strict_types=1);

namespace App\Services\Fitscan;

use App\Models\Measurement;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Exports per-field measurement-correction examples as JSONL files on
 * the local Laravel filesystem disk. JSONL because each row is
 * independently consumable: a Python training pipeline streams the file
 * with `for line in open(path): json.loads(line)` instead of loading
 * the whole array into memory.
 *
 * The user_id is hashed (SHA-256 truncated to 16 chars) into
 * `subject_anon` so a downstream training set carries the per-subject
 * grouping signal needed for stratified train/test splits without
 * leaking real user identifiers. Same input gives the same hash, so a
 * subject's measurements stay grouped across export runs.
 *
 * Inc 1C-a moved the per-field explosion from a Postgres view to PHP
 * because measurements.data_mm + ai_baseline_mm + manual_overrides_mm
 * are now envelope-encrypted at rest. The cast on the Measurement
 * model decrypts each row; this service iterates section/field pairs
 * in app memory to produce the same output shape the view used to
 * emit. The wire format of the JSONL files is unchanged.
 *
 * RTBF / privacy contract: SoftDeletes on Measurement already filters
 * deleted_at IS NULL, so soft-deleted users' rows never leave the box.
 * When a user is hard-purged (post-recovery-window cron), the next
 * export naturally drops their rows. Models trained on snapshots
 * containing those rows must be retired separately - fitscan/training
 * README covers that.
 *
 * Step 1 of the Fitscan continuous-learning roadmap. Pure data
 * plumbing, no model training here.
 */
class CorrectionExportService
{
    /** Where exports land. Lives under the private storage disk so the
     * files aren't web-accessible by default. */
    public const EXPORT_SUBDIR = 'fitscan-training';

    /** Hash truncation length. 16 hex chars = 64 bits = collision
     * probability ~negligible for human-scale subject pools. */
    private const HASH_LEN = 16;

    /**
     * Run the export.
     *
     * @param  CarbonImmutable|null  $since  Only include rows confirmed at or
     *                                       after this instant. Null = all rows.
     * @return array{rows: int, path: string, file: string}
     */
    public function export(?CarbonImmutable $since = null): array
    {
        $disk = $this->disk();
        $filename = $this->filename($since);
        $relativePath = self::EXPORT_SUBDIR.'/'.$filename;

        // Touch the file early so an empty result still produces a
        // discoverable artifact (operators grep for "rows: 0" in the
        // CLI output and know the export ran cleanly).
        $disk->put($relativePath, '');

        // Stream Measurement models via cursor() so the table doesn't
        // pull every row into PHP memory. Each model arrives with the
        // three encrypted columns transparently decrypted by the
        // EnvelopeEncrypted cast.
        $query = Measurement::query()
            ->where('source', 'ai_photo')
            ->whereNotNull('ai_baseline_mm')
            ->whereNotNull('data_mm')
            ->orderBy('confirmed_at');

        if ($since !== null) {
            $query = $query->where('confirmed_at', '>=', $since);
        }

        $count = 0;
        $absolutePath = $disk->path($relativePath);
        $handle = fopen($absolutePath, 'w');
        if ($handle === false) {
            throw new \RuntimeException("Failed to open export file: $absolutePath");
        }

        try {
            foreach ($query->cursor() as $measurement) {
                foreach ($this->explodeRows($measurement) as $row) {
                    fwrite($handle, $this->rowToJsonl($row)."\n");
                    $count++;
                }
            }
        } finally {
            fclose($handle);
        }

        return [
            'rows' => $count,
            'path' => $relativePath,
            'file' => $absolutePath,
        ];
    }

    /**
     * Iterate (section, field) pairs of ai_baseline_mm and emit one
     * stdClass per pair matching the columns the old SQL view exposed.
     * Pairs where the AI value or the final value is missing,
     * non-numeric, or where the two columns disagree on shape are
     * skipped silently - same conservative filter the view used.
     *
     * Public so tests can exercise the explosion without spinning up
     * the disk + file plumbing in export().
     *
     * @return \Generator<int, object>
     */
    public function explodeRows(Measurement $m): \Generator
    {
        /** @var array<string, array<string, mixed>> $aiBaseline */
        $aiBaseline = is_array($m->ai_baseline_mm) ? $m->ai_baseline_mm : [];
        /** @var array<string, array<string, mixed>> $finalData */
        $finalData = is_array($m->data_mm) ? $m->data_mm : [];
        /** @var array<string, array<string, mixed>> $overrides */
        $overrides = is_array($m->manual_overrides_mm) ? $m->manual_overrides_mm : [];
        $landmarks = $m->landmarks_normalized;

        foreach ($aiBaseline as $sectionKey => $section) {
            if (! is_array($section)) {
                continue;
            }
            foreach ($section as $fieldKey => $aiValue) {
                $finalValue = $finalData[$sectionKey][$fieldKey] ?? null;
                if ($aiValue === null || $finalValue === null) {
                    continue;
                }
                if (! is_numeric($aiValue) || ! is_numeric($finalValue)) {
                    continue;
                }
                $ai = (int) $aiValue;
                $final = (int) $finalValue;
                $wasCorrected = isset($overrides[$sectionKey][$fieldKey]);

                /** @var \Illuminate\Support\Carbon|null $createdAt */
                $createdAt = $m->created_at;
                /** @var \Illuminate\Support\Carbon|null $confirmedAt */
                $confirmedAt = $m->confirmed_at;

                yield (object) [
                    'measurement_id' => $m->id,
                    'user_id' => $m->user_id,
                    'section' => $sectionKey,
                    'field' => $fieldKey,
                    'ai_value_mm' => $ai,
                    'final_value_mm' => $final,
                    'delta_mm' => $final - $ai,
                    'was_corrected' => $wasCorrected,
                    'landmarks' => $landmarks !== null ? json_encode($landmarks) : null,
                    'photo_disk' => $m->photo_disk,
                    'photo_public_id' => $m->photo_public_id,
                    'source' => $m->source,
                    'extracted_at' => $createdAt?->toDateTimeString(),
                    'confirmed_at' => $confirmedAt?->toDateTimeString(),
                ];
            }
        }
    }

    /**
     * Hash a user_id into a stable anonymised subject identifier.
     * Public so callers (tests, ad-hoc scripts) can produce matching
     * hashes without re-implementing the algorithm.
     */
    public function anonymiseSubject(string $userId): string
    {
        return substr(hash('sha256', $userId), 0, self::HASH_LEN);
    }

    /**
     * Delete JSONL exports older than `$retentionDays`. Caps the
     * worst-case "a user requested deletion but their rows still
     * sit in a cached export" window at the retention period.
     *
     * Pairs with the daily user-purge cron , that one removes the
     * user from the live `correction_examples` view, so any export
     * regenerated post-purge is automatically clean. Combined with
     * this retention sweep, deleted users' rows leave the system
     * within `retentionDays + (worst-case export interval)`.
     *
     * Returns the number of files removed for the schedule log.
     */
    public function purgeOlderThan(int $retentionDays): int
    {
        if ($retentionDays < 1) {
            throw new \InvalidArgumentException(
                "retentionDays must be >= 1, got {$retentionDays}",
            );
        }

        $disk = $this->disk();
        $cutoff = CarbonImmutable::now()->subDays($retentionDays)->getTimestamp();
        $removed = 0;

        foreach ($disk->files(self::EXPORT_SUBDIR) as $relativePath) {
            // Defence in depth , only act on .jsonl files, never
            // anything else that might end up in the directory.
            if (! str_ends_with($relativePath, '.jsonl')) {
                continue;
            }
            if ($disk->lastModified($relativePath) < $cutoff) {
                $disk->delete($relativePath);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Project a view row onto the JSONL line shape. Keeps the JSON
     * compact (no pretty-print) , every byte saved multiplies across
     * millions of training rows.
     */
    private function rowToJsonl(object $row): string
    {
        $payload = [
            'example_id' => $row->measurement_id,
            'subject_anon' => $this->anonymiseSubject((string) $row->user_id),
            'section' => $row->section,
            'field' => $row->field,
            'ai_value_mm' => (int) $row->ai_value_mm,
            'final_value_mm' => (int) $row->final_value_mm,
            'delta_mm' => (int) $row->delta_mm,
            'was_corrected' => (bool) $row->was_corrected,
            'landmarks' => $row->landmarks !== null
                ? json_decode((string) $row->landmarks, true)
                : null,
            'photo_disk' => $row->photo_disk,
            'photo_public_id' => $row->photo_public_id,
            'extracted_at' => $row->extracted_at,
            'confirmed_at' => $row->confirmed_at,
        ];

        // JSON_UNESCAPED_SLASHES keeps file paths readable; flags chosen
        // to maximise grep-ability of the output.
        return json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    private function filename(?CarbonImmutable $since): string
    {
        $stamp = CarbonImmutable::now()->format('Y-m-d-His');
        if ($since === null) {
            return "full-{$stamp}.jsonl";
        }
        $sinceStamp = $since->format('Y-m-d');

        return "since-{$sinceStamp}--{$stamp}.jsonl";
    }

    private function disk(): Filesystem
    {
        return Storage::disk(
            (string) config('measurements.local_disk', 'local'),
        );
    }
}
