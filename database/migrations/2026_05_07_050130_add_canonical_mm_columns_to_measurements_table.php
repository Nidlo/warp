<?php

declare(strict_types=1);

use App\Services\Measurement\UnitConverter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S1B — Canonical mm-integer storage + AI baseline / manual override
 * separation on `measurements`. Additive: legacy `data` + `unit` columns
 * stay in place during transition; the frontend display path keeps
 * reading `data` until S2 switches it. The four new columns:
 *
 *   data_mm              JSONB NOT NULL DEFAULT '{}'   canonical state
 *   ai_baseline_mm       JSONB NULL                    frozen AI snapshot, NULL for manual rows
 *   manual_overrides_mm  JSONB NOT NULL DEFAULT '{}'   sparse {section: {field: mm}} of human edits
 *   confirmed_at         TIMESTAMPTZ NULL              when a human last confirmed the values
 *
 * Backfill runs in a single transaction so a partial failure doesn't
 * leave half the rows with stale `data_mm`. (B-LV-02)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->jsonb('data_mm')->default('{}')->after('data');
            $table->jsonb('ai_baseline_mm')->nullable()->after('data_mm');
            $table->jsonb('manual_overrides_mm')->default('{}')->after('ai_baseline_mm');
            $table->timestampTz('confirmed_at')->nullable()->after('source');
        });

        $converter = new UnitConverter;

        DB::transaction(function () use ($converter): void {
            DB::table('measurements')
                ->select('id', 'data', 'unit', 'source', 'updated_at')
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($converter): void {
                    foreach ($rows as $row) {
                        $data = $this->decodeJson($row->data);
                        $dataMm = $converter->payloadToMm($data, $row->unit ?: 'cm');
                        $isAi = $row->source === 'ai_photo';

                        DB::table('measurements')
                            ->where('id', $row->id)
                            ->update([
                                'data_mm' => json_encode($dataMm),
                                'ai_baseline_mm' => $isAi ? json_encode($dataMm) : null,
                                'manual_overrides_mm' => json_encode((object) []),
                                // Best-guess implicit-confirm timestamp: the row's last
                                // edit. Could also use created_at; updated_at reflects
                                // intent more accurately when an edit followed.
                                'confirmed_at' => $row->updated_at,
                            ]);
                    }
                });
        });
    }

    public function down(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->dropColumn([
                'data_mm',
                'ai_baseline_mm',
                'manual_overrides_mm',
                'confirmed_at',
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
};
