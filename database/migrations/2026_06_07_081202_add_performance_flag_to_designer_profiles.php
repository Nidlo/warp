<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Internal performance-review flag. Set by the recompute command when a
     * designer's on-time rate is genuinely poor over a meaningful sample, so
     * ops can audit the network. Persisted (not just computed) so the admin
     * panel can sort + filter on it. Never exposed in the public GraphQL schema.
     */
    public function up(): void
    {
        Schema::table('designer_profiles', function (Blueprint $table) {
            $table->timestamp('performance_flagged_at')->nullable()->after('on_time_rate');
            $table->string('performance_flag_reason')->nullable()->after('performance_flagged_at');
            $table->index('performance_flagged_at');
        });
    }

    public function down(): void
    {
        Schema::table('designer_profiles', function (Blueprint $table) {
            $table->dropIndex(['performance_flagged_at']);
            $table->dropColumn(['performance_flagged_at', 'performance_flag_reason']);
        });
    }
};
