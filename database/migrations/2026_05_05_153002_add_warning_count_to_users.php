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
            // 3 warnings auto-suspends for 24h via ModerationService::warnUser.
            $table->unsignedInteger('warning_count')->default(0)->after('trust_level');
            $table->timestamp('deactivated_until')->nullable()->after('deactivated_at');
            $table->index('warning_count');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['warning_count']);
            $table->dropColumn(['warning_count', 'deactivated_until']);
        });
    }
};
