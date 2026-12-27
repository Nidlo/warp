<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stage_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('organization_id')->nullable()->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('stage_template_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('stage_template_id')->constrained('stage_templates')->cascadeOnDelete();
            $table->string('name', 40);
            $table->unsignedSmallInteger('position');
            $table->string('maps_to', 20);
            $table->timestamps();

            $table->unique(['stage_template_id', 'position']);
        });

        Schema::create('order_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('name', 40);
            $table->unsignedSmallInteger('position');
            $table->string('maps_to', 20);
            $table->timestamps();

            $table->unique(['order_id', 'position']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignUuid('current_step_id')->nullable()->constrained('order_steps')->nullOnDelete();
        });

        Schema::table('order_updates', function (Blueprint $table) {
            $table->foreignUuid('step_id')->nullable()->constrained('order_steps')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_updates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('step_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('current_step_id');
        });

        Schema::dropIfExists('order_steps');
        Schema::dropIfExists('stage_template_steps');
        Schema::dropIfExists('stage_templates');
    }
};
