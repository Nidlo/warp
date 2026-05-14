<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blueprint_options', function (Blueprint $table) {
            $table->boolean('is_default')->default(false)->after('label');
            $table->boolean('is_pending')->default(false)->after('is_default');
            $table->foreignUuid('created_by_user_id')->nullable()->after('is_pending')
                ->constrained('users')->nullOnDelete();

            $table->index(['category', 'is_pending']);
        });

        // Every option that exists before this migration was admin-seeded —
        // mark them as defaults so the admin UI can distinguish curated
        // entries from user-submitted ones at a glance. New user-suggested
        // rows land with is_default=false and is_pending=true.
        DB::table('blueprint_options')->update(['is_default' => true]);
    }

    public function down(): void
    {
        Schema::table('blueprint_options', function (Blueprint $table) {
            $table->dropIndex(['category', 'is_pending']);
            $table->dropConstrainedForeignId('created_by_user_id');
            $table->dropColumn(['is_default', 'is_pending']);
        });
    }
};
