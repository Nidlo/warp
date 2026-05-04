<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            // Client-supplied UUID per payment attempt. Same key = same network request,
            // not a new tap. Unique per (order_id, type, idempotency_key) so the client can
            // safely retry without creating a duplicate Payment row.
            $table->string('idempotency_key', 36)->nullable()->after('reference');

            $table->unique(['order_id', 'type', 'idempotency_key'], 'payments_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropUnique('payments_idempotency_unique');
            $table->dropColumn('idempotency_key');
        });
    }
};
