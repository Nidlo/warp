<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The `correction_examples` view depends on `measurements.user_id`,
        // so Postgres refuses to alter the column while the view exists.
        // Drop → alter → recreate is the standard pattern; the view's
        // definition is reproduced below so this migration is self-contained.
        DB::statement('DROP VIEW IF EXISTS correction_examples');

        Schema::table('measurements', function (Blueprint $table) {
            // A designer can now take measurements for a walk-in client who
            // doesn't yet have an account. The measurement is parked against
            // their phone number; AuthService::linkOrphansByPhone() rebinds
            // it to the user_id when they sign up via OTP/social. Mirrors
            // the orders.client_id + orders.client_phone pattern.
            $table->uuid('user_id')->nullable()->change();

            $table->string('pending_client_phone', 20)->nullable()->after('user_id');
            $table->index('pending_client_phone');
        });

        $this->recreateCorrectionExamplesView();
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS correction_examples');

        Schema::table('measurements', function (Blueprint $table) {
            $table->dropIndex(['pending_client_phone']);
            $table->dropColumn('pending_client_phone');
            // Restoring NOT NULL on user_id would fail if any orphan rows
            // remain — the rollback path is "claim or delete those first".
            $table->uuid('user_id')->nullable(false)->change();
        });

        $this->recreateCorrectionExamplesView();
    }

    /**
     * Exact reproduction of the view created in
     * 2026_05_07_180753_create_correction_examples_view. Kept in sync if
     * that file changes — flag the duplication if it ever drifts.
     */
    private function recreateCorrectionExamplesView(): void
    {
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
