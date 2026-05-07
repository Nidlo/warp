<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Step 1 of the Fitscan continuous-learning roadmap.
 *
 * Explodes per-measurement JSONB columns into per-field rows that a
 * future calibrator model can train on. Every AI-extracted measurement
 * field becomes a row carrying:
 *   - ai_value_mm   : what Fitscan returned
 *   - final_value_mm: what the user/designer accepted
 *   - delta_mm      : final - ai (the label the calibrator predicts)
 *   - was_corrected : whether a human overrode the AI value
 *   - landmarks     : MediaPipe pose for feature extraction
 *   - photo_disk +
 *     photo_public_id: how to fetch the source image when training
 *
 * Both corrected and un-corrected rows are surfaced so the model
 * doesn't learn "always make a correction" from corrections-only
 * data — un-corrected examples are evidence the AI was right.
 *
 * Soft-deleted measurements (RTBF path) are excluded automatically.
 *
 * Postgres-only: relies on `jsonb_each` LATERAL joins. The dev +
 * test + prod stack is all Postgres per CLAUDE.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        // CREATE OR REPLACE so re-runs of this migration in dev / on
        // schema iteration don't trip on a stale view.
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

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS correction_examples');
    }
};
