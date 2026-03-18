<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('countries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->string('iso2', 2)->unique();
            $table->string('iso3', 3)->unique();
            $table->string('phone_code', 10);          // 233, 234, 1, 44
            $table->string('capital', 100)->nullable();
            $table->string('currency', 5)->nullable();  // GHS, NGN, USD
            $table->string('currency_name', 100)->nullable();
            $table->string('currency_symbol', 10)->nullable();
            $table->string('native', 100)->nullable();
            $table->string('region', 50)->nullable();
            $table->string('subregion', 100)->nullable();
            $table->string('emoji', 10)->nullable();
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();

            // Platform-specific toggles
            $table->boolean('is_active')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(999);

            // Phone validation metadata (set for active countries)
            $table->unsignedTinyInteger('phone_digits')->nullable();
            $table->boolean('phone_starts_with_zero')->default(false);
            $table->string('phone_placeholder', 30)->nullable();

            $table->timestamps();

            $table->index('is_active');
            $table->index('region');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('countries');
    }
};
