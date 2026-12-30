<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Check-ins and their reviews live on order_updates beside the status
 * moves; the kind tells them apart and keeps them from the client. Null
 * is a status move.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_updates', function (Blueprint $table) {
            $table->string('kind')->nullable()->after('step_id');
            $table->index(['order_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::table('order_updates', function (Blueprint $table) {
            $table->dropIndex(['order_id', 'kind']);
            $table->dropColumn('kind');
        });
    }
};
