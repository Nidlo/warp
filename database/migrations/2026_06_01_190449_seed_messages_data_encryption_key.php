<?php

declare(strict_types=1);

use App\Services\Security\EnvelopeEncryptionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Generate the first Data Encryption Key for the 'messages' scope.
     * Must run BEFORE the encrypt_existing_message_bodies migration so
     * the in-migration backfill has a DEK to encrypt against.
     */
    public function up(): void
    {
        app(EnvelopeEncryptionService::class)->createInitialDek('messages');
    }

    public function down(): void
    {
        DB::table('data_encryption_keys')
            ->where('scope', 'messages')
            ->delete();
    }
};
