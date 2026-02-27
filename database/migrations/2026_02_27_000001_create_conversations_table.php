<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('designer_id')->constrained('users');
            $table->foreignUuid('client_id')->constrained('users');
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->unique('order_id');
            $table->index('designer_id');
            $table->index('client_id');
            $table->index(['designer_id', 'last_message_at']);
            $table->index(['client_id', 'last_message_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
