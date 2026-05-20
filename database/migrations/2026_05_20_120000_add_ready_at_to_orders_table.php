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
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('ready_at')->nullable()->after('delivered_at');
        });

        DB::transaction(function (): void {
            DB::statement(<<<'SQL'
                UPDATE orders o
                SET ready_at = sub.first_ready_at
                FROM (
                    SELECT order_id, MIN(created_at) AS first_ready_at
                    FROM order_updates
                    WHERE to_status = 'ready'
                    GROUP BY order_id
                ) sub
                WHERE o.id = sub.order_id
            SQL);

            DB::statement(<<<'SQL'
                UPDATE orders
                SET ready_at = delivered_at
                WHERE ready_at IS NULL
                  AND delivered_at IS NOT NULL
                  AND status IN ('ready', 'delivered')
            SQL);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('ready_at');
        });
    }
};
