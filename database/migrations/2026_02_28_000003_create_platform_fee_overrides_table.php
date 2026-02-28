<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_fee_overrides', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('designer_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('rate'); // percentage (0-100)
            $table->string('reason')->nullable(); // why this override exists
            $table->foreignUuid('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('designer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_fee_overrides');
    }
};
