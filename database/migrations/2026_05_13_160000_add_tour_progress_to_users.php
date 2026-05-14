<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-user record of which feature walk-through tours they've seen.
     * Shape: { "<tourId>": "completed" | "skipped" }. A missing key means
     * the tour hasn't fired yet. Stored as JSONB so we can query
     * "users who completed the new-order tour" later for product
     * analytics without an extra table. Default `'{}'` so existing rows
     * read as "no tours seen" and pick up first-visit fires correctly.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->jsonb('tour_progress')
                ->default(\Illuminate\Support\Facades\DB::raw("'{}'::jsonb"))
                ->after('style_profile_generated_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('tour_progress');
        });
    }
};
