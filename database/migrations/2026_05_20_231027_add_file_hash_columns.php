<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('avatar_file_hash', 64)->nullable()->after('avatar_public_id');
            $table->index('avatar_file_hash');
        });

        Schema::table('verification_documents', function (Blueprint $table) {
            $table->string('document_file_hash', 64)->nullable()->after('document_public_id');
            $table->index(['user_id', 'type', 'document_file_hash'], 'verification_documents_dedup_lookup');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['avatar_file_hash']);
            $table->dropColumn('avatar_file_hash');
        });

        Schema::table('verification_documents', function (Blueprint $table) {
            $table->dropIndex('verification_documents_dedup_lookup');
            $table->dropColumn('document_file_hash');
        });
    }
};
