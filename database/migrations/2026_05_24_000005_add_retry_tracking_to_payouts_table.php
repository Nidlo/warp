<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visibility for the queued ProcessPayoutJob retry loop. Without this
 * a designer keeps phoning support saying "no SMS yet" and ops has no
 * fast way to see whether the job has been retrying, how many times,
 * and what the last gateway error was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempt_count')->default(0)->after('status');
            $table->timestamp('last_attempt_at')->nullable()->after('attempt_count');
            $table->text('last_error')->nullable()->after('last_attempt_at');
        });
    }

    public function down(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropColumn(['attempt_count', 'last_attempt_at', 'last_error']);
        });
    }
};
