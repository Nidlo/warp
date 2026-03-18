<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('designer_profiles', function (Blueprint $table) {
            $table->unsignedInteger('profile_views_count')->default(0);
            $table->unsignedInteger('profile_views_this_week')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('designer_profiles', function (Blueprint $table) {
            $table->dropColumn(['profile_views_count', 'profile_views_this_week']);
        });
    }
};
