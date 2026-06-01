<?php

declare(strict_types=1);

use App\Services\Security\EnvelopeEncryptionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Generate the first Data Encryption Key for the 'measurements'
     * scope. The body-measurement re-encryption migration that runs
     * AFTER this one will use this key.
     *
     * Idempotent: skips the insert if a current row for the scope
     * already exists (so a refresh against an environment that
     * provisioned the DEK out-of-band stays correct).
     */
    public function up(): void
    {
        $exists = DB::table('data_encryption_keys')
            ->where('scope', 'measurements')
            ->whereNull('retired_at')
            ->exists();

        if ($exists) {
            return;
        }

        app(EnvelopeEncryptionService::class)->createInitialDek('measurements');
    }

    public function down(): void
    {
        DB::table('data_encryption_keys')
            ->where('scope', 'measurements')
            ->delete();
    }
};
