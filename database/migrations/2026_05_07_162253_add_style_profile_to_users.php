<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // Cached style profile from Fitscan's /style/classify endpoint.
            // Whole payload (body shape, palette, silhouettes, etc.) lives
            // in the JSONB so we can extend the shape without migrations.
            $table->jsonb('style_profile')->nullable()->after('quiet_hours_end');
            $table->timestamp('style_profile_generated_at')->nullable()->after('style_profile');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['style_profile', 'style_profile_generated_at']);
        });
    }
};
