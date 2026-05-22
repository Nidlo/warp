<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_schedule_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained()->cascadeOnDelete();
            // Production stage this installment is due at. Maps to OrderStatus
            // values (at_confirmation = before order leaves the pending
            // state, at_delivered = on / after delivery confirmation, etc.).
            $table->string('stage', 30);
            // Exactly one of percent_x100 / amount_pesewas is set per row.
            // percent_x100 stores percentages as integer hundredths
            // (e.g. 50.25% -> 5025) so we never round-trip through float.
            $table->unsignedSmallInteger('percent_x100')->nullable();
            $table->integer('amount_pesewas')->nullable();
            // Display order on the editor. UI sorts by this; ties broken by stage.
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['order_id', 'stage']);
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_schedule_items');
    }
};
