<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->index(['order_id', 'type', 'status'], 'payments_order_type_status_index');
            $table->index(['payer_id', 'status'], 'payments_payer_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_order_type_status_index');
            $table->dropIndex('payments_payer_status_index');
        });
    }
};
