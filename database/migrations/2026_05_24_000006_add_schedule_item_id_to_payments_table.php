<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tag each Payment with the schedule item it targets (when one was
 * specified at initiation). Lets the client pay installments one at
 * a time instead of always being forced into "pay the full balance"
 * after the first installment lands. Nullable: legacy two-stage
 * deposit/balance payments + payments before this column existed
 * keep working unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignUuid('schedule_item_id')
                ->nullable()
                ->after('payment_link_id')
                ->constrained('payment_schedule_items')
                ->nullOnDelete();

            $table->index('schedule_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['schedule_item_id']);
            $table->dropIndex(['schedule_item_id']);
            $table->dropColumn('schedule_item_id');
        });
    }
};
