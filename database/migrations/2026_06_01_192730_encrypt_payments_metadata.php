<?php

declare(strict_types=1);

use App\Services\Security\EnvelopeEncryptionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Encrypt payments.metadata at rest under the 'payments' DEK.
     *
     * metadata is the raw Paystack / Moolre response. It commonly
     * contains: client phone, masked PAN, vendor session IDs, OTP
     * sessions, full gateway error strings. D-01 PII; a DB leak today
     * exposes all of it.
     *
     * Sequence:
     *   1. Seed the 'payments' DEK (idempotent).
     *   2. Snapshot rows (id, metadata JSON text), drop the JSONB
     *      shape and re-declare as TEXT so ciphertext can live there.
     *   3. Re-encrypt each row inline.
     */
    public function up(): void
    {
        $svc = app(EnvelopeEncryptionService::class);
        $svc->createInitialDek('payments');

        $rows = DB::table('payments')
            ->select(['id', 'metadata'])
            ->whereNotNull('metadata')
            ->get();

        DB::statement('ALTER TABLE payments ALTER COLUMN metadata TYPE TEXT USING metadata::text');

        foreach ($rows as $row) {
            $raw = (string) $row->metadata;
            if ($raw === '' || $svc->looksLikeEnvelope($raw)) {
                continue;
            }
            $decoded = json_decode($raw, true);
            $canonical = json_encode($decoded, JSON_UNESCAPED_UNICODE);
            if ($canonical === false) {
                continue;
            }
            DB::table('payments')
                ->where('id', $row->id)
                ->update(['metadata' => $svc->encrypt('payments', $canonical)]);
        }
    }

    public function down(): void
    {
        $svc = app(EnvelopeEncryptionService::class);

        $rows = DB::table('payments')
            ->select(['id', 'metadata'])
            ->whereNotNull('metadata')
            ->get();

        foreach ($rows as $row) {
            $raw = (string) $row->metadata;
            if ($svc->looksLikeEnvelope($raw)) {
                DB::table('payments')
                    ->where('id', $row->id)
                    ->update(['metadata' => $svc->decrypt('payments', $raw)]);
            }
        }

        DB::statement('ALTER TABLE payments ALTER COLUMN metadata TYPE JSONB USING metadata::jsonb');

        DB::table('data_encryption_keys')
            ->where('scope', 'payments')
            ->delete();
    }
};
