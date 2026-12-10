<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S4 - Per-measurement snapshot history. One row per "moment the values
 * meaningfully changed": create, update, AI re-scan apply, override
 * reset. Powers the longitudinal diff Snad asked for in the original
 * brief ("if I gain weight I take another picture, the system should
 * notice the calf has reduced and update").
 *
 * Per-field history is computed at query time by walking these JSONB
 * payloads - keeping snapshots whole avoids an N-row write on every
 * measurement update and matches how the diff UI consumes them
 * (full-state-vs-full-state).
 *
 * The initial-state backfill captures one snapshot per existing row
 * using its current `data_mm` so the history view isn't empty for
 * pre-S4 measurements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('measurement_snapshots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('measurement_id')
                ->constrained('measurements')
                ->cascadeOnDelete();
            $table->jsonb('data_mm')->default('{}');
            // Provenance - used by the history UI to badge each entry
            // ("Initial AI extraction" / "You corrected 3 fields" /
            // "Re-scan diff applied" / etc.).
            $table->string('source_kind', 32);
            $table->text('notes')->nullable();
            $table->timestampTz('recorded_at')->index();
            // BIGSERIAL `seq` is the strictly-monotonic insertion-order
            // tiebreaker. Carbon::now() can collide on the same microsecond
            // during fast back-to-back service calls (create immediately
            // followed by applyRescan), so the history UI orders by
            // `seq DESC` and recorded_at is purely a human-displayed
            // timestamp. Postgres SERIAL allows a non-PK auto-increment
            // column.
            $table->bigInteger('seq')->autoIncrement()->unique();
            $table->timestamps();

            $table->index(['measurement_id', 'recorded_at']);
            $table->index(['measurement_id', 'seq']);
        });

        // Backfill: capture the current state of every existing measurement
        // as its first snapshot. Without this, history queries return
        // empty arrays for every row that pre-dates S4.
        DB::transaction(function (): void {
            DB::table('measurements')
                ->select('id', 'data_mm', 'source', 'confirmed_at', 'updated_at', 'created_at')
                ->orderBy('id')
                ->chunkById(500, function ($rows): void {
                    foreach ($rows as $row) {
                        DB::table('measurement_snapshots')->insert([
                            'id' => (string) \Illuminate\Support\Str::uuid(),
                            'measurement_id' => $row->id,
                            'data_mm' => $row->data_mm ?? '{}',
                            'source_kind' => $row->source === 'ai_photo'
                                ? 'ai_extraction'
                                : 'manual_entry',
                            'recorded_at' => $row->confirmed_at
                                ?? $row->updated_at
                                ?? $row->created_at,
                        ]);
                    }
                });
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('measurement_snapshots');
    }
};
