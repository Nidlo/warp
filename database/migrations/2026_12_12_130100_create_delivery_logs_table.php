<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per notification per channel: status and estimated cost only.
 * No column holds the message text or the recipient's address.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('notification_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            $table->string('category', 20);
            $table->string('provider_message_id', 128)->nullable()->index();
            $table->string('status', 16);
            $table->unsignedInteger('cost_estimate_minor')->default(0);
            $table->string('error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['notification_id', 'channel']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_logs');
    }
};
