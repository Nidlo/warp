<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Envelope-encryption registry.
     *
     * One row per (scope, version). The DEK column holds the data
     * encryption key wrapped under the current KEK; the KEK is
     * derived from APP_KEY today and will be swapped to a KMS /
     * Vault call without touching this table or row payloads.
     *
     * Rows are append-only: rotating a scope inserts a new row with
     * an incremented version. Older rows stay so existing ciphertext
     * (which records the version it was sealed under) can still be
     * decrypted until those rows are re-encrypted under the new DEK.
     */
    public function up(): void
    {
        Schema::create('data_encryption_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('scope', 64);
            $table->unsignedInteger('version')->default(1);
            // Base64-encoded {nonce || ciphertext} of the raw DEK,
            // sealed with libsodium secretbox under the KEK.
            $table->text('wrapped_dek');
            // Set when this DEK is no longer the active one for the
            // scope. Decrypt paths still load it; encrypt paths skip
            // it. Null = current.
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['scope', 'version']);
            $table->index(['scope', 'retired_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_encryption_keys');
    }
};
