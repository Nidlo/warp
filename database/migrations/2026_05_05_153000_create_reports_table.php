<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unified moderation queue. Polymorphic — target_type holds the FQ model name
 * (Message / DesignerProfile / Review / User). Independent of the existing
 * `review_reports` table which records the per-user-per-review dedup row used
 * to drive auto-hide thresholds — `reports` is the admin-side queue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('reporter_id')->constrained('users')->restrictOnDelete();
            $table->string('target_type');
            $table->uuid('target_id');
            $table->text('reason');
            $table->string('category', 30);
            $table->string('status', 20)->default('open');
            $table->text('resolution_notes')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('metadata')->default('{}');
            $table->timestamps();

            $table->index('status');
            $table->index(['target_type', 'target_id']);
            $table->index('reporter_id');
            $table->index(['resolved_by', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};
