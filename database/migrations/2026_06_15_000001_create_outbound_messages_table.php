<?php

declare(strict_types=1);

use App\Services\Security\EnvelopeEncryptionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persistent log of every outbound transactional SMS / email (OTP +
     * notifications). Replaces the previous fire-and-forget model so admin
     * can inspect, retry, and re-check delivery status. The body column is
     * envelope-encrypted under the 'messaging' scope, so the DEK is seeded
     * here before any row can be written.
     */
    public function up(): void
    {
        Schema::create('outbound_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('channel');
            $table->string('category')->default('general');
            $table->string('provider')->nullable();
            $table->string('recipient');
            $table->string('sender_id')->nullable();
            $table->string('subject')->nullable();
            $table->text('body');
            $table->string('status');
            $table->string('provider_message_id')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('attempts')->default(1);
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('meta')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamps();

            $table->index(['channel', 'status']);
            $table->index('recipient');
            $table->index('category');
            $table->index('created_at');
        });

        app(EnvelopeEncryptionService::class)->createInitialDek('messaging');
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_messages');

        DB::table('data_encryption_keys')
            ->where('scope', 'messaging')
            ->delete();
    }
};
