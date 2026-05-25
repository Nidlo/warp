<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-designer surcharge override. Both rate fields are nullable so a
 * designer can override the country baseline on either dimension
 * independently (or set both to null and inherit fully).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('designer_payment_surcharge_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('designer_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('nidlo_margin_bps')->nullable();
            $table->unsignedInteger('nidlo_margin_cap_pesewas')->nullable();
            $table->timestamps();

            $table->unique('designer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('designer_payment_surcharge_rates');
    }
};
