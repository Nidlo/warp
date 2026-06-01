<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Generalises the existing counter_price / counter_message into a
 * two-way proposal: either client OR designer can propose, the other
 * party accepts. The new columns record WHO proposed and WHEN, which
 * is what the acceptance check needs to reject self-acceptance.
 *
 * Existing rows keep their counter_price untouched; counter_price_by
 * is null for legacy proposals, which is treated by the service as
 * "designer-initiated" (the only origin pre-this-migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->uuid('counter_price_by')->nullable()->after('counter_message');
            $table->timestamp('counter_price_at')->nullable()->after('counter_price_by');

            $table->foreign('counter_price_by')
                ->references('id')->on('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['counter_price_by']);
            $table->dropColumn(['counter_price_by', 'counter_price_at']);
        });
    }
};
