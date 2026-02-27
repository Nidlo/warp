<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->integer('counter_price')->nullable()->after('budget_max');
            $table->text('counter_message')->nullable()->after('counter_price');
            $table->string('decline_reason', 255)->nullable()->after('counter_message');
            $table->integer('confirmed_price')->nullable()->after('decline_reason');
            $table->timestamp('delivered_at')->nullable()->after('notes');
            $table->timestamp('cancelled_at')->nullable()->after('delivered_at');
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete()->after('cancelled_at');
            $table->string('cancel_reason', 255)->nullable()->after('cancelled_by');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['cancelled_by']);
            $table->dropColumn([
                'counter_price',
                'counter_message',
                'decline_reason',
                'confirmed_price',
                'delivered_at',
                'cancelled_at',
                'cancelled_by',
                'cancel_reason',
            ]);
        });
    }
};
