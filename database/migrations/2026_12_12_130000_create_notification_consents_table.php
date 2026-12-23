<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only history of every consent a user gave or withdrew, per
 * category and channel. A null category covers every category, as when a
 * whole chat app is disconnected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_consents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 20)->nullable();
            $table->string('channel', 20);
            $table->boolean('granted');
            $table->string('source', 32);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_consents');
    }
};
