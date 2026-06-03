<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Envelope-encryption key registry.
     *
     * One row per (scope, version). wrapped_dek holds the Data
     * Encryption Key sealed under the current Key Encryption Key.
     * The KEK is derived from APP_KEY today and will be swapped to a
     * KMS / Vault call without touching this table or any row payloads
     * (see docs/security/encryption.md).
     *
     * Rows are append-only. Rotating a scope inserts a new row with
     * an incremented version. Older rows stay so existing ciphertext,
     * which records the version it was sealed under, can still be
     * decrypted until those rows are re-encrypted under the new DEK.
     */
    public function up(): void
    {
        Schema::create('data_encryption_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('scope', 64);
            $table->unsignedInteger('version')->default(1);
            $table->text('wrapped_dek');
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
