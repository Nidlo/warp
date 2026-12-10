<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S2.5c - Persist the ImageKit URL of the AI-extracted photo so the
 * editable LandmarkOverlay can re-render the saved corrections on a
 * future visit. Without this, `landmarks_normalized` (S2.5b) is
 * coordinates without a photo to overlay them on.
 *
 * `photo_public_id` lives alongside the URL so the right-to-be-forgotten
 * deletion path can call `ImageKitService::delete($publicId)` cleanly
 * (the URL alone isn't enough).
 *
 * Both nullable - manual rows have no photo; legacy AI rows that
 * pre-date this column also stay null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->string('photo_url', 500)->nullable()->after('landmarks_normalized');
            $table->string('photo_public_id', 100)->nullable()->after('photo_url');
        });
    }

    public function down(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->dropColumn(['photo_url', 'photo_public_id']);
        });
    }
};
