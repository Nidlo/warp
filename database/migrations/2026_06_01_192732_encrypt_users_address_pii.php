<?php

declare(strict_types=1);

use App\Services\Security\EnvelopeEncryptionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Encrypt users.address_line + postal_code at rest under the
     * 'users_pii' DEK.
     *
     * Both columns are already TEXT so no schema change is needed.
     * Phone + email are deliberately NOT covered here - they are
     * lookup keys; encrypting them requires hash-and-lookup
     * architecture (Inc 1C+).
     */
    public function up(): void
    {
        $svc = app(EnvelopeEncryptionService::class);
        $svc->createInitialDek('users_pii');

        // The original column widths (varchar(255) for address_line,
        // varchar(20) for postal_code) cannot hold ciphertext.
        // Envelope output is ~1.4x plaintext for the binary payload
        // plus the version prefix plus base64 overhead - widen both
        // to TEXT so the cast never overflows.
        DB::statement('ALTER TABLE users ALTER COLUMN address_line TYPE TEXT');
        DB::statement('ALTER TABLE users ALTER COLUMN postal_code TYPE TEXT');

        foreach (['address_line', 'postal_code'] as $col) {
            DB::table('users')
                ->whereNotNull($col)
                ->orderBy('id')
                ->chunkById(200, function ($rows) use ($svc, $col): void {
                    foreach ($rows as $row) {
                        $raw = (string) $row->{$col};
                        if ($raw === '' || $svc->looksLikeEnvelope($raw)) {
                            continue;
                        }
                        DB::table('users')
                            ->where('id', $row->id)
                            ->update([$col => $svc->encrypt('users_pii', $raw)]);
                    }
                });
        }
    }

    public function down(): void
    {
        $svc = app(EnvelopeEncryptionService::class);

        foreach (['address_line', 'postal_code'] as $col) {
            DB::table('users')
                ->whereNotNull($col)
                ->orderBy('id')
                ->chunkById(200, function ($rows) use ($svc, $col): void {
                    foreach ($rows as $row) {
                        $raw = (string) $row->{$col};
                        if (! $svc->looksLikeEnvelope($raw)) {
                            continue;
                        }
                        DB::table('users')
                            ->where('id', $row->id)
                            ->update([$col => $svc->decrypt('users_pii', $raw)]);
                    }
                });
        }

        DB::table('data_encryption_keys')
            ->where('scope', 'users_pii')
            ->delete();

        DB::statement('ALTER TABLE users ALTER COLUMN address_line TYPE VARCHAR(255)');
        DB::statement('ALTER TABLE users ALTER COLUMN postal_code TYPE VARCHAR(20)');
    }
};
