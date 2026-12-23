<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chat apps a user has connected (Telegram, WhatsApp, and later Messenger
 * and Instagram). Email and SMS are not rows here: they are the user's own
 * email and phone columns. One chat handle belongs to one account only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_channels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            $table->string('identifier', 64);
            $table->timestamp('verified_at')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->text('metadata')->nullable();
            $table->string('consent_source', 32)->nullable();
            $table->timestamps();

            $table->unique(['channel', 'identifier']);
            $table->index(['user_id', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_channels');
    }
};
