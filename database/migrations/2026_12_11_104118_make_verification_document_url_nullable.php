<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * New identity documents are stored on the private disk and served only
 * through short-lived signed URLs, so they have no public URL to record.
 * `document_url` keeps the CDN URL of documents uploaded before this
 * change and is null for private ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verification_documents', function (Blueprint $table): void {
            $table->string('document_url')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('verification_documents')->whereNull('document_url')->update(['document_url' => '']);
        Schema::table('verification_documents', function (Blueprint $table): void {
            $table->string('document_url')->nullable(false)->change();
        });
    }
};
