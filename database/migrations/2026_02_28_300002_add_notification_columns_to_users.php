<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('fcm_token')->nullable()->after('deactivated_at');
            $table->jsonb('notification_preferences')->nullable()->after('fcm_token');
            $table->time('quiet_hours_start')->nullable()->after('notification_preferences');
            $table->time('quiet_hours_end')->nullable()->after('quiet_hours_start');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['fcm_token', 'notification_preferences', 'quiet_hours_start', 'quiet_hours_end']);
        });
    }
};
