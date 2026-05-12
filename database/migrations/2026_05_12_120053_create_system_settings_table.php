<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Generic key/value store for runtime-configurable settings that the
 * admin panel can mutate without a redeploy. First use case is the
 * Fitscan integration (URL + admin API key); future settings can ride
 * on the same table.
 *
 * `key` is the primary key — there's only ever one row per setting.
 * `value` is JSONB so we can store strings, ints, objects, bools
 * without per-type columns. `updated_by` points at the admin who
 * touched it last; audit_logs has the full timeline.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->string('key', 100)->primary();
            $table->jsonb('value')->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_settings');
    }
};
