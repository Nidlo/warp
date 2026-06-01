<?php

declare(strict_types=1);

use App\Services\Security\EnvelopeEncryptionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Inc 1C-a: encrypt the three body-measurement columns at rest.
     *
     * data_mm, ai_baseline_mm, and manual_overrides_mm hold integer
     * millimetre values per garment section/field. Body data is the
     * single most sensitive D-01 PII in the system - it cannot be
     * remediated by re-issuance the way a phone or email can.
     *
     * The correction_examples SQL view (Fitscan training-data export)
     * depends on jsonb_each() against these columns and cannot survive
     * the encryption. The view is dropped here; CorrectionExportService
     * was rewritten in the same commit to do the explosion in PHP after
     * the cast decrypts each row.
     *
     * Sequence:
     *   1. Drop the correction_examples view (re-created downward).
     *   2. Seed the 'measurements' DEK.
     *   3. Snapshot existing JSONB rows.
     *   4. ALTER each column from JSONB to TEXT.
     *   5. Re-encrypt each snapshotted row under the DEK.
     */
    public function up(): void
    {
        DB::statement('DROP VIEW IF EXISTS correction_examples');

        $svc = app(EnvelopeEncryptionService::class);
        $svc->createInitialDek('measurements');

        $rows = DB::table('measurements')
            ->select(['id', 'data_mm', 'manual_overrides_mm', 'ai_baseline_mm'])
            ->get();

        foreach (['data_mm', 'manual_overrides_mm', 'ai_baseline_mm'] as $col) {
            DB::statement("ALTER TABLE measurements ALTER COLUMN {$col} TYPE TEXT USING {$col}::text");
        }

        foreach ($rows as $row) {
            $updates = [];
            foreach (['data_mm', 'manual_overrides_mm', 'ai_baseline_mm'] as $col) {
                $raw = $row->{$col};
                if ($raw === null) {
                    continue;
                }
                if ($svc->looksLikeEnvelope((string) $raw)) {
                    continue;
                }
                $decoded = json_decode((string) $raw, true);
                if (! is_array($decoded)) {
                    continue;
                }
                $canonical = json_encode($decoded, JSON_UNESCAPED_UNICODE);
                if ($canonical === false) {
                    continue;
                }
                $updates[$col] = $svc->encrypt('measurements', $canonical);
            }
            if ($updates !== []) {
                DB::table('measurements')->where('id', $row->id)->update($updates);
            }
        }
    }

    public function down(): void
    {
        $svc = app(EnvelopeEncryptionService::class);

        $rows = DB::table('measurements')
            ->select(['id', 'data_mm', 'manual_overrides_mm', 'ai_baseline_mm'])
            ->get();

        foreach ($rows as $row) {
            $updates = [];
            foreach (['data_mm', 'manual_overrides_mm', 'ai_baseline_mm'] as $col) {
                $raw = $row->{$col};
                if ($raw === null || ! $svc->looksLikeEnvelope((string) $raw)) {
                    continue;
                }
                $updates[$col] = $svc->decrypt('measurements', (string) $raw);
            }
            if ($updates !== []) {
                DB::table('measurements')->where('id', $row->id)->update($updates);
            }
        }

        foreach (['data_mm', 'manual_overrides_mm', 'ai_baseline_mm'] as $col) {
            DB::statement("ALTER TABLE measurements ALTER COLUMN {$col} TYPE JSONB USING {$col}::jsonb");
        }

        DB::table('data_encryption_keys')
            ->where('scope', 'measurements')
            ->delete();

        // Recreate the dropped view exactly as
        // 2026_05_12_211130_make_measurements_support_pending_clients defined it
        // so a full rollback restores the prior shape.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE VIEW correction_examples AS
            SELECT
                m.id AS measurement_id,
                m.user_id,
                section.key AS section,
                field.key AS field,
                ((m.ai_baseline_mm -> section.key -> field.key)::text)::int
                    AS ai_value_mm,
                ((m.data_mm -> section.key -> field.key)::text)::int
                    AS final_value_mm,
                ((m.data_mm -> section.key -> field.key)::text)::int
                    - ((m.ai_baseline_mm -> section.key -> field.key)::text)::int
                    AS delta_mm,
                ((m.manual_overrides_mm -> section.key -> field.key) IS NOT NULL)
                    AS was_corrected,
                m.landmarks_normalized AS landmarks,
                m.photo_disk,
                m.photo_public_id,
                m.source,
                m.created_at AS extracted_at,
                m.confirmed_at
            FROM measurements m
            CROSS JOIN LATERAL jsonb_each(m.ai_baseline_mm) AS section
            CROSS JOIN LATERAL jsonb_each(section.value) AS field
            WHERE
                m.source = 'ai_photo'
                AND m.ai_baseline_mm IS NOT NULL
                AND m.data_mm IS NOT NULL
                AND m.deleted_at IS NULL
                AND (m.ai_baseline_mm -> section.key -> field.key) IS NOT NULL
                AND (m.data_mm -> section.key -> field.key) IS NOT NULL
                AND jsonb_typeof(m.ai_baseline_mm -> section.key -> field.key)
                    IN ('number', 'string')
                AND jsonb_typeof(m.data_mm -> section.key -> field.key)
                    IN ('number', 'string')
        SQL);
    }
};
