<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('payer_id')->constrained('users')->cascadeOnDelete();
            $table->integer('amount'); // pesewas
            $table->string('currency', 3)->default('GHS');
            $table->string('type', 20); // deposit, balance, refund
            $table->string('method', 20); // card, momo_mtn, momo_vodafone, momo_airteltigo
            $table->string('status', 20)->default('pending'); // pending, success, failed, refunded
            $table->string('reference', 100)->unique(); // STITCH-{short_id}-{timestamp}
            $table->string('provider_reference', 100)->nullable()->unique(); // Paystack reference
            $table->string('provider_status', 50)->nullable(); // Raw Paystack status
            $table->timestamp('paid_at')->nullable();
            $table->jsonb('metadata')->nullable(); // Raw Paystack response data
            $table->timestamps();

            $table->index('order_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
