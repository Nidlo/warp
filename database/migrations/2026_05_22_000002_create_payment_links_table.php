<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained()->cascadeOnDelete();
            // Optional: link is tied to a specific installment. When null
            // the link is a "full outstanding balance" link.
            $table->foreignUuid('schedule_item_id')
                ->nullable()
                ->constrained('payment_schedule_items')
                ->nullOnDelete();
            $table->string('label', 100);
            $table->integer('amount_pesewas');
            $table->string('token', 64)->unique();
            // PaymentLinkStatus: active, used, revoked.
            $table->string('status', 20)->default('active');
            $table->timestamp('used_at')->nullable();
            // FK back to the Payment row produced when this link is paid.
            // Nullable because Slice 3 wires up the unauthenticated
            // initiate flow; in Slice 2 a paid link is closed in code
            // but no Payment is linked yet.
            $table->foreignUuid('payment_id')
                ->nullable()
                ->constrained('payments')
                ->nullOnDelete();
            $table->timestamps();

            $table->index('order_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_links');
    }
};
