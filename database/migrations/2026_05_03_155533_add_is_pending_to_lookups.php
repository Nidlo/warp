<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds `is_pending` to the user-extensible lookup tables. Designers /
     * clients who add a new specialization or city via the FE land in the
     * pending bucket; an admin moderation pass flips the flag and the value
     * appears in default search filters.
     *
     * Default false on existing rows so seeded values stay live without a
     * data backfill. (BE-NIDLO-LOOKUP-08)
     */
    public function up(): void
    {
        Schema::table('specializations', function (Blueprint $table): void {
            $table->boolean('is_pending')->default(false)->after('is_quick_filter');
            $table->index('is_pending');
        });

        Schema::table('cities', function (Blueprint $table): void {
            $table->boolean('is_pending')->default(false)->after('is_default');
            $table->index('is_pending');
        });
    }

    public function down(): void
    {
        Schema::table('specializations', function (Blueprint $table): void {
            $table->dropIndex(['is_pending']);
            $table->dropColumn('is_pending');
        });

        Schema::table('cities', function (Blueprint $table): void {
            $table->dropIndex(['is_pending']);
            $table->dropColumn('is_pending');
        });
    }
};
