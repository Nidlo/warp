<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds an index on `users.fcm_token`. The token is looked up by value
     * during FCM unregister handling — when Firebase reports a token as
     * `UNREGISTERED` we run `User::where('fcm_token', $token)->update(...)`
     * to clear the stale row. Without the index that's a sequential scan
     * over the entire users table on every push-notification failure.
     * (BE-NIDLO-PUSH-04 / BE-M16)
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->index('fcm_token');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['fcm_token']);
        });
    }
};
