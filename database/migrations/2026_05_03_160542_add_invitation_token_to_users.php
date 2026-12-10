<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds `invitation_token` to users - the token consumed when a user
     * signs up via a curated-beta invite link. Indexed because admin
     * tooling will need to look up "all signups from invite X" for
     * cohort analysis. (BE-NIDLO-AUTH-21)
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('invitation_token', 64)->nullable()->after('referral_code');
            $table->index('invitation_token');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['invitation_token']);
            $table->dropColumn('invitation_token');
        });
    }
};
