<?php

declare(strict_types=1);

use App\Services\Security\EnvelopeEncryptionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Encrypt body-measurement columns at rest under the 'measurements'
     * envelope DEK. D-01 (PII encrypted at rest) for the most sensitive
     * PII in the system: body data cannot be re-issued if leaked.
     *
     * Sequence (private beta, low row count - acceptable to do inline):
     *   1. Read every row's current JSONB plaintext.
     *   2. Alter the three columns from JSONB to TEXT.
     *   3. Re-encrypt and write each row back under the DEK seeded by
     *      the immediately preceding migration.
     *
     * Larger deployments would split this into add-new-column +
     * artisan-backfill + drop-old-column. The runbook in
     * docs/security/encryption.md spells that out.
     */
    public function up(): void
    {
        $rows = DB::table('measurements')
            ->select(['id', 'data_mm', 'manual_overrides_mm', 'ai_baseline_mm'])
            ->get();

        foreach (['data_mm', 'manual_overrides_mm', 'ai_baseline_mm'] as $col) {
            DB::statement("ALTER TABLE measurements ALTER COLUMN {$col} TYPE TEXT USING {$col}::text");
        }

        $svc = app(EnvelopeEncryptionService::class);

        foreach ($rows as $row) {
            $updates = [];
            foreach (['data_mm', 'manual_overrides_mm', 'ai_baseline_mm'] as $col) {
                $raw = $row->{$col};
                if ($raw === null) {
                    continue;
                }
                // The ALTER above coerced JSONB to its text serialization,
                // which is still valid JSON; re-encode through PHP to
                // strip any Postgres whitespace and to validate it.
                $decoded = json_decode((string) $raw, true);
                $canonical = json_encode($decoded, JSON_UNESCAPED_UNICODE);
                if ($canonical === false) {
                    continue;
                }
                $updates[$col] = $svc->encrypt('measurements', $canonical);
            }
            if ($updates !== []) {
                DB::table('measurements')->where('id', $row->id)->update($updates);
            }
        }
    }

    public function down(): void
    {
        // Best-effort reversal: decrypt each row's columns and convert
        // the TEXT columns back to JSONB. Drops to plaintext.
        $rows = DB::table('measurements')
            ->select(['id', 'data_mm', 'manual_overrides_mm', 'ai_baseline_mm'])
            ->get();

        $svc = app(EnvelopeEncryptionService::class);

        foreach ($rows as $row) {
            $updates = [];
            foreach (['data_mm', 'manual_overrides_mm', 'ai_baseline_mm'] as $col) {
                $raw = $row->{$col};
                if ($raw === null) {
                    continue;
                }
                $updates[$col] = $svc->looksLikeEnvelope((string) $raw)
                    ? $svc->decrypt('measurements', (string) $raw)
                    : (string) $raw;
            }
            if ($updates !== []) {
                DB::table('measurements')->where('id', $row->id)->update($updates);
            }
        }

        foreach (['data_mm', 'manual_overrides_mm', 'ai_baseline_mm'] as $col) {
            DB::statement("ALTER TABLE measurements ALTER COLUMN {$col} TYPE JSONB USING {$col}::jsonb");
        }
    }
};
