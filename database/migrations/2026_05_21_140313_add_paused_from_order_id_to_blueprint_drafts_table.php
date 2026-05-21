<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blueprint_drafts', function (Blueprint $table) {
            // Inverse of converted_order_id. Set when the draft is born
            // out of pausing an active order to renegotiate. The draft
            // snapshots that order's blueprint / budget / deadline and
            // lets either side edit before resume. The source order's
            // deposit + payments stay linked to the source order, so on
            // resume the draft folds back INTO the same order (un-pause)
            // instead of creating a new one.
            $table->foreignUuid('paused_from_order_id')->nullable()
                ->after('converted_order_id')
                ->constrained('orders')->nullOnDelete();

            $table->index('paused_from_order_id');
        });
    }

    public function down(): void
    {
        Schema::table('blueprint_drafts', function (Blueprint $table) {
            $table->dropForeign(['paused_from_order_id']);
            $table->dropIndex(['paused_from_order_id']);
            $table->dropColumn('paused_from_order_id');
        });
    }
};
