<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('payment_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('designer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('order_id')->constrained()->cascadeOnDelete();

            // Amounts (all in pesewas)
            $table->integer('gross_amount');     // total payment amount
            $table->integer('platform_fee');     // fee deducted
            $table->unsignedSmallInteger('fee_rate'); // rate applied (%)
            $table->integer('net_amount');        // amount transferred to designer

            // Transfer details
            $table->string('provider', 20);       // moolre or paystack
            $table->string('status', 20)->default('pending'); // pending, processing, success, failed
            $table->string('reference', 100)->unique(); // PAYOUT-{short_id}-{timestamp}
            $table->string('provider_reference', 100)->nullable();
            $table->string('recipient_phone', 20)->nullable(); // designer's phone
            $table->string('recipient_network', 20)->nullable(); // mtn, vodafone, airteltigo
            $table->string('recipient_name')->nullable();

            $table->timestamp('transferred_at')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();

            $table->index('designer_id');
            $table->index('status');
            $table->index('payment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payouts');
    }
};
