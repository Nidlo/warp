<?php

declare(strict_types=1);

use App\Services\Measurement\UnitConverter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S1c - Drop the legacy `data` JSONB and `unit` string columns from
 * `measurements`. Post-S1B/S2/S4 every read path goes through `data_mm`,
 * the canonical mm-integer storage; the legacy columns have been
 * write-only since their consumers moved over. The frontend kept a
 * fallback path (`if (!useMm) read data + unit`) which this sprint
 * also removes.
 *
 * Both columns are restorable in `down()` from `data_mm` via the
 * existing UnitConverter - every mm-integer value reconstitutes
 * cleanly to cm at 1-decimal precision, which is the precision the
 * old `data` column carried in practice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->dropColumn(['data', 'unit']);
        });
    }

    public function down(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->jsonb('data')->default('{}')->after('label');
            $table->string('unit', 10)->default('cm')->after('data');
        });

        // Reconstitute from data_mm so a rollback doesn't leave half the
        // codebase reading empty `data`.
        $converter = new UnitConverter;

        DB::transaction(function () use ($converter): void {
            DB::table('measurements')
                ->select('id', 'data_mm')
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($converter): void {
                    foreach ($rows as $row) {
                        $mm = is_string($row->data_mm)
                            ? json_decode($row->data_mm, true)
                            : $row->data_mm;
                        if (! is_array($mm)) {
                            $mm = [];
                        }
                        $cm = [];
                        foreach ($mm as $section => $fields) {
                            if (! is_array($fields)) {
                                continue;
                            }
                            $out = [];
                            foreach ($fields as $field => $value) {
                                $out[$field] = $value === null
                                    ? null
                                    : round($converter->mmToCm((float) $value), 1);
                            }
                            $cm[$section] = $out;
                        }

                        DB::table('measurements')
                            ->where('id', $row->id)
                            ->update([
                                'data' => json_encode($cm),
                                'unit' => 'cm',
                            ]);
                    }
                });
        });
    }
};
