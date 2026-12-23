<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Designer signup is invite-only. An admin issues a one-time code; only its
 * SHA-256 hash is stored, so a database read never reveals a usable code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('designer_invitations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code_hash', 64)->unique();
            // Who the code was issued for, so admins can tell invites apart.
            $table->string('note', 200)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('used_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('designer_invitations');
    }
};
