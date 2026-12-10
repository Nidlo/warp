<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S3 - Per-order garment ease deltas. Distinct from
 * `measurements.manual_overrides_mm`, which corrects the body
 * measurement-of-record. An ease is the designer's allowance for THIS
 * order ("this Kaba should sit 1 inch loose at the bust") - same client,
 * different garment, different ease.
 *
 * Stored as signed mm so designers can both add room (+25) and take-in
 * (-15). Unique per (order, section, field) - only one ease entry per
 * field per order; setting a new value upserts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_garment_eases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')
                ->constrained('orders')
                ->cascadeOnDelete();
            $table->string('section', 64);
            $table->string('field', 64);
            $table->integer('delta_mm');
            $table->text('note')->nullable();
            $table->foreignUuid('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['order_id', 'section', 'field']);
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_garment_eases');
    }
};
