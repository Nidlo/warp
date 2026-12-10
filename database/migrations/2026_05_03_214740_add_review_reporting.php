<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds review-reporting moderation. (BE-NIDLO-REVIEW-06 + REVIEW-07)
     *
     * - `reviews.report_count` denormalised counter for the threshold check
     * - `reviews.hidden_at` timestamp set when auto-hide fires; visible
     *   queries filter on `whereNull('hidden_at')`. Admin restore = null
     *   it back out.
     * - `reviews.hide_reason` short tag, e.g. `auto_threshold`, used for
     *   admin moderation queue grouping.
     * - `review_reports` audit row per report - unique (review_id, reporter_id)
     *   so a single user can't double-report to inflate the count.
     */
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table): void {
            $table->unsignedInteger('report_count')->default(0)->after('designer_responded_at');
            $table->timestamp('hidden_at')->nullable()->after('report_count');
            $table->string('hide_reason', 40)->nullable()->after('hidden_at');
            $table->index('hidden_at');
        });

        Schema::create('review_reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('review_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 200);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['review_id', 'reporter_id'], 'review_reports_unique_per_reporter');
            $table->index('review_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_reports');

        Schema::table('reviews', function (Blueprint $table): void {
            $table->dropIndex(['hidden_at']);
            $table->dropColumn(['report_count', 'hidden_at', 'hide_reason']);
        });
    }
};
