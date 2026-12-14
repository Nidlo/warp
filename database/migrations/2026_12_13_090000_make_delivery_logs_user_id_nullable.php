<?php

declare(strict_types=1);

use App\Models\DeliveryLog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A designer's own WhatsApp message to a walk-in client has no recipient
 * account, so its delivery log row carries no user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_logs', function (Blueprint $table) {
            $table->uuid('user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DeliveryLog::query()->whereNull('user_id')->delete();

        Schema::table('delivery_logs', function (Blueprint $table) {
            $table->uuid('user_id')->nullable(false)->change();
        });
    }
};
