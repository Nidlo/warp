<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('recorded_by')->constrained('users')->cascadeOnDelete(); // client who recorded
            $table->foreignUuid('confirmed_by')->nullable()->constrained('users')->nullOnDelete(); // designer who confirmed/rejected

            $table->integer('amount'); // in pesewas
            $table->string('method', 30); // cash, direct_momo, bank_transfer, other
            $table->string('status', 20)->default('pending'); // pending, confirmed, rejected
            $table->date('paid_at'); // date the payment was made
            $table->text('notes')->nullable(); // client's description
            $table->text('rejection_reason')->nullable(); // designer's reason for rejection

            // Proof screenshots (stored as ImageKit URLs)
            $table->jsonb('proof_images')->nullable(); // array of { url, fileId, thumbnailUrl }

            $table->jsonb('metadata')->nullable();
            $table->timestamps();

            $table->index('order_id');
            $table->index('recorded_by');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_payments');
    }
};
