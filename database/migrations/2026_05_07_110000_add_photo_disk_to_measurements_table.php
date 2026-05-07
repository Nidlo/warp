<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Records WHICH storage disk the measurement photo lives on so the
 * GraphQL `photoUrl` resolver can build the right URL at read time
 * (local route / ImageKit URL / Backblaze signed URL). Default
 * `'local'` keeps body-scan PII off third-party CDNs unless the env
 * explicitly opts into one.
 *
 * Existing rows backfill to `'imagekit'` because S2.5c originally
 * uploaded to ImageKit — their `photo_url` already holds the IK URL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            // Nullable: rows without a photo (manual entries, soft-deleted
            // PII-wiped rows) legitimately have no disk. New AI rows
            // explicitly set this to 'local' (or whatever disk the
            // upload service used).
            $table->string('photo_disk', 20)
                ->nullable()
                ->after('photo_public_id');
        });

        // Anything written under S2.5c's original implementation went to
        // ImageKit. Backfill so the resolver knows to return photo_url.
        DB::table('measurements')
            ->whereNotNull('photo_url')
            ->update(['photo_disk' => 'imagekit']);
    }

    public function down(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->dropColumn('photo_disk');
        });
    }
};
