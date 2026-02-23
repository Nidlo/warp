<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blueprint_garment_fields', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('garment_type', 100);
            $table->string('field_group', 50);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['garment_type', 'field_group']);
            $table->index('garment_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_garment_fields');
    }
};
