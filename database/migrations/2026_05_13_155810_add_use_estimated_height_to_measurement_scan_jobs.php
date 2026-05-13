<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sprint 35 — when the user submits the AI scan without a heightCm AND
     * without a reference-object size AND with this flag set, Fitscan
     * estimates the person's height directly from the front photo using
     * Claude vision (door frames, furniture, body proportions). Default
     * false: leaving it unset keeps the old behaviour where the resolver
     * either uses the supplied/stored value or errors out.
     */
    public function up(): void
    {
        Schema::table('measurement_scan_jobs', function (Blueprint $table) {
            $table->boolean('use_estimated_height')->default(false)->after('reference_object_cm');
        });
    }

    public function down(): void
    {
        Schema::table('measurement_scan_jobs', function (Blueprint $table) {
            $table->dropColumn('use_estimated_height');
        });
    }
};
