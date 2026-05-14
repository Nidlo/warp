<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lifecycle of one AI body-scan attempt. The synchronous
     * `extractAiMeasurements` mutation 504'd at the proxy for any scan
     * that took more than ~60s (HMR2 with cold SMPL load needs 30-60s
     * routinely). Move the scan into a queued job + status row so the
     * mutation returns immediately with a jobId; the frontend polls
     * (or, in Sprint 33b, subscribes to Reverb) for completion.
     *
     * Failed jobs retain their uploaded image paths so the frontend can
     * re-submit the same photos without making the user re-pick from
     * the camera roll. `expires_at` drives the GC sweep.
     */
    public function up(): void
    {
        Schema::create('measurement_scan_jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();

            // queued | running | completed | failed | image_rejected
            $table->string('status', 32)->default('queued');

            // Paths relative to the `scan_jobs` storage disk (see
            // config/filesystems.php). Persisted at dispatch time so retry
            // doesn't need re-upload.
            $table->string('front_image_path');
            $table->string('side_image_path')->nullable();
            $table->unsignedSmallInteger('height_cm')->nullable();

            // Successful pipeline output — measurements + landmarks + photo refs.
            // Matches the previous `ExtractAiMeasurementsResult` GraphQL shape.
            $table->jsonb('result_data')->nullable();

            // image_quality | upstream_unavailable | upstream_error |
            //   claude_failed | unknown
            // FE branches on this to decide retry CTA copy.
            $table->string('error_category', 64)->nullable();
            $table->text('error_message')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            // 24h after creation for failed jobs (retry window); successful jobs
            // hand off to the measurement record on save and the job can be
            // GC'd immediately. PurgeExpiredScanJobs walks rows where
            // expires_at < now.
            $table->timestamp('expires_at');

            $table->timestamps();

            $table->index('status');
            $table->index('expires_at');
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('measurement_scan_jobs');
    }
};
