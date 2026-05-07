<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S2.5b — Persistable per-landmark coordinates (the AI extraction's
 * pose, optionally corrected by the user via the editable
 * LandmarkOverlay). Shape: `{<name>: {x: float, y: float, visibility: float}}`
 * with names matching MediaPipe (e.g. left_shoulder, right_hip).
 *
 * Nullable — only AI-sourced rows that opted into the editable
 * overlay carry corrections; manual rows have no landmarks.
 *
 * Photo URL persistence (so the saved corrections can be re-rendered
 * on the original image) is deferred to S2.5c — it depends on wiring
 * an ImageKit upload pipeline into the AI flow, which is its own
 * concern.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->jsonb('landmarks_normalized')->nullable()->after('manual_overrides_mm');
        });
    }

    public function down(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->dropColumn('landmarks_normalized');
        });
    }
};
