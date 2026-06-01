<?php

declare(strict_types=1);

use App\Services\Security\EnvelopeEncryptionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Encrypt verification_documents.rejection_reason at rest under
     * the 'verification' DEK.
     *
     * The column holds admin reasoning about why a KYC document was
     * rejected. The text often paraphrases identity-document
     * features ("DOB on card doesn't match form", "selfie blurred",
     * etc.) which is PII even when the underlying image is not in
     * scope of this increment.
     *
     * Column is already TEXT.
     */
    public function up(): void
    {
        $svc = app(EnvelopeEncryptionService::class);
        $svc->createInitialDek('verification');

        DB::table('verification_documents')
            ->whereNotNull('rejection_reason')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($svc): void {
                foreach ($rows as $row) {
                    $raw = (string) $row->rejection_reason;
                    if ($raw === '' || $svc->looksLikeEnvelope($raw)) {
                        continue;
                    }
                    DB::table('verification_documents')
                        ->where('id', $row->id)
                        ->update(['rejection_reason' => $svc->encrypt('verification', $raw)]);
                }
            });
    }

    public function down(): void
    {
        $svc = app(EnvelopeEncryptionService::class);

        DB::table('verification_documents')
            ->whereNotNull('rejection_reason')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($svc): void {
                foreach ($rows as $row) {
                    $raw = (string) $row->rejection_reason;
                    if (! $svc->looksLikeEnvelope($raw)) {
                        continue;
                    }
                    DB::table('verification_documents')
                        ->where('id', $row->id)
                        ->update(['rejection_reason' => $svc->decrypt('verification', $raw)]);
                }
            });

        DB::table('data_encryption_keys')
            ->where('scope', 'verification')
            ->delete();
    }
};
