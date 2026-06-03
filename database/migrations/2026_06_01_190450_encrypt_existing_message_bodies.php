<?php

declare(strict_types=1);

use App\Services\Security\EnvelopeEncryptionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Re-encrypt every existing message body under the 'messages'
     * envelope DEK. After this runs, the raw `body` column holds
     * "v{N}:base64(...)" ciphertext; the Eloquent cast on Message
     * surfaces plaintext to the application transparently.
     *
     * Column type already TEXT - no schema change. Idempotent: skips
     * rows that already look like ciphertext (re-running the migration,
     * or a row that was inserted between the seed and this step via
     * code that already had the cast active).
     *
     * Private beta scale (low row count) - acceptable to do inline.
     * The runbook in docs/security/encryption.md describes the
     * batched / artisan-backfill pattern for higher volumes.
     */
    public function up(): void
    {
        $svc = app(EnvelopeEncryptionService::class);

        DB::table('messages')
            ->whereNotNull('body')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($svc): void {
                foreach ($rows as $row) {
                    $body = (string) $row->body;
                    if ($body === '' || $svc->looksLikeEnvelope($body)) {
                        continue;
                    }
                    DB::table('messages')
                        ->where('id', $row->id)
                        ->update(['body' => $svc->encrypt('messages', $body)]);
                }
            });
    }

    public function down(): void
    {
        // Best-effort: decrypt each row back to plaintext. Rows already
        // in plaintext (legacy fallback) are left as-is.
        $svc = app(EnvelopeEncryptionService::class);

        DB::table('messages')
            ->whereNotNull('body')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($svc): void {
                foreach ($rows as $row) {
                    $body = (string) $row->body;
                    if (! $svc->looksLikeEnvelope($body)) {
                        continue;
                    }
                    DB::table('messages')
                        ->where('id', $row->id)
                        ->update(['body' => $svc->decrypt('messages', $body)]);
                }
            });
    }
};
