<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('client_id')->constrained('users');
            $table->foreignUuid('designer_id')->constrained('users');
            $table->foreignUuid('measurement_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('blueprint');
            $table->string('status', 30)->default('pending');
            $table->integer('budget_min');
            $table->integer('budget_max');
            $table->dateTime('deadline');
            $table->boolean('is_rush')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['client_id', 'status']);
            $table->index(['designer_id', 'status']);
            $table->index('deadline');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
