<?php

declare(strict_types=1);

use App\Services\Security\EnvelopeEncryptionService;
use App\Services\Security\PiiLookupService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hash-and-encrypt users.phone and users.email at rest.
     *
     * Phone + email are lookup keys (login, signup dedupe, walk-in
     * claim) so envelope encryption alone breaks every WHERE clause -
     * encrypt is nonce-randomised, so the same input produces a
     * different ciphertext on every write.
     *
     * The fix is the standard hash-and-lookup pattern:
     *   1. Add deterministic HMAC-SHA256 hash columns
     *      (PiiLookupService keyed by a KEK-derived pepper).
     *   2. Backfill the hashes from the existing plaintext.
     *   3. Swap the UNIQUE constraint from the plaintext columns to
     *      the hash columns.
     *   4. ALTER the plaintext columns to TEXT so ciphertext fits.
     *   5. Seed the 'users_lookup' DEK and re-encrypt every row.
     *
     * After this migration the plaintext columns are unreadable in
     * a DB dump, but the application can still look users up by
     * exact phone or email through the matching hash. Substring
     * search (ILIKE) is gone by design - admins paste the exact
     * value, the same way WhatsApp / Telegram search works.
     */
    public function up(): void
    {
        $svc = app(EnvelopeEncryptionService::class);
        $lookup = app(PiiLookupService::class);

        // Step 1 - add hash columns. char(64) holds the lowercase
        // hex output of HMAC-SHA256 (PiiLookupService). Chose hex
        // over BYTEA because Eloquent's default parameter binding
        // sends binary as a UTF-8-checked string under Postgres and
        // 0x80+ bytes get rejected. Hex roundtrips through every
        // driver without special handling.
        Schema::table('users', function (Blueprint $table): void {
            $table->char('phone_hash', 64)->nullable()->after('phone');
            $table->char('email_hash', 64)->nullable()->after('email');
            $table->index('phone_hash', 'users_phone_hash_lookup');
            $table->index('email_hash', 'users_email_hash_lookup');
        });

        // Step 2 - backfill. Read raw plaintext (the cast isn't on the
        // model yet at migration time), compute the hash, write back.
        DB::table('users')
            ->select(['id', 'phone', 'email'])
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($lookup): void {
                foreach ($rows as $row) {
                    $updates = [];
                    if ($row->phone !== null && $row->phone !== '') {
                        $updates['phone_hash'] = $lookup->forPhone((string) $row->phone);
                    }
                    if ($row->email !== null && $row->email !== '') {
                        $normalised = mb_strtolower(trim((string) $row->email));
                        $updates['email_hash'] = $lookup->forEmail($normalised);
                    }
                    if ($updates !== []) {
                        DB::table('users')->where('id', $row->id)->update($updates);
                    }
                }
            });

        // Step 3 - swap the UNIQUE constraint. Plaintext uniqueness is
        // about to become meaningless (every encrypt is non-deterministic).
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique('users_phone_unique');
            $table->dropUnique('users_email_unique');
            $table->unique('phone_hash', 'users_phone_hash_unique');
            $table->unique('email_hash', 'users_email_hash_unique');
        });

        // Step 4 - widen the plaintext columns to TEXT. varchar(20) for
        // phone and varchar(255) for email cannot hold ciphertext.
        DB::statement('ALTER TABLE users ALTER COLUMN phone TYPE TEXT');
        DB::statement('ALTER TABLE users ALTER COLUMN email TYPE TEXT');

        // Step 5 - seed the DEK and encrypt every row.
        $svc->createInitialDek('users_lookup');

        DB::table('users')
            ->select(['id', 'phone', 'email'])
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($svc): void {
                foreach ($rows as $row) {
                    $updates = [];
                    foreach (['phone', 'email'] as $col) {
                        $raw = $row->{$col};
                        if ($raw === null || $raw === '') {
                            continue;
                        }
                        if ($svc->looksLikeEnvelope((string) $raw)) {
                            continue;
                        }
                        $updates[$col] = $svc->encrypt('users_lookup', (string) $raw);
                    }
                    if ($updates !== []) {
                        DB::table('users')->where('id', $row->id)->update($updates);
                    }
                }
            });
    }

    public function down(): void
    {
        $svc = app(EnvelopeEncryptionService::class);

        // Decrypt every row back to plaintext.
        DB::table('users')
            ->select(['id', 'phone', 'email'])
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($svc): void {
                foreach ($rows as $row) {
                    $updates = [];
                    foreach (['phone', 'email'] as $col) {
                        $raw = $row->{$col};
                        if ($raw === null || ! $svc->looksLikeEnvelope((string) $raw)) {
                            continue;
                        }
                        $updates[$col] = $svc->decrypt('users_lookup', (string) $raw);
                    }
                    if ($updates !== []) {
                        DB::table('users')->where('id', $row->id)->update($updates);
                    }
                }
            });

        // Restore the original column widths. Anything that grew past
        // the legacy widths after re-decryption (impossible for our
        // E.164 phones) would have to be re-handled out of band.
        DB::statement('ALTER TABLE users ALTER COLUMN phone TYPE VARCHAR(20)');
        DB::statement('ALTER TABLE users ALTER COLUMN email TYPE VARCHAR(255)');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique('users_phone_hash_unique');
            $table->dropUnique('users_email_hash_unique');
            $table->unique('phone', 'users_phone_unique');
            $table->unique('email', 'users_email_unique');
            $table->dropIndex('users_phone_hash_lookup');
            $table->dropIndex('users_email_hash_lookup');
            $table->dropColumn(['phone_hash', 'email_hash']);
        });

        DB::table('data_encryption_keys')
            ->where('scope', 'users_lookup')
            ->delete();
    }
};
