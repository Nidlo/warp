<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A body photo goes to the AI measurer only with the user's consent for
 * that scan. Each consent is recorded with the wording version, time and
 * IP, and backs exactly one scan; its id is what Fitscan receives as the
 * scan's subject, instead of the user's own id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_photo_consents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('consent_version', 40);
            $table->string('ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::table('measurement_scan_jobs', function (Blueprint $table): void {
            $table->foreignUuid('ai_photo_consent_id')
                ->nullable()
                ->unique()
                ->constrained('ai_photo_consents')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('measurement_scan_jobs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('ai_photo_consent_id');
        });
        Schema::dropIfExists('ai_photo_consents');
    }
};
