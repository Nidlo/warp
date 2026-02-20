<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('bio')->nullable();
            $table->jsonb('specializations')->nullable();
            $table->integer('pricing_min')->nullable();
            $table->integer('pricing_max')->nullable();
            $table->jsonb('portfolio_images')->nullable();
            $table->boolean('is_organization')->default(false);
            $table->string('org_name')->nullable();
            $table->integer('team_size')->nullable();
            $table->jsonb('equipment')->nullable();
            $table->decimal('rating_avg', 3, 2)->default(0);
            $table->integer('total_reviews')->default(0);
            $table->integer('orders_completed')->default(0);
            $table->decimal('on_time_rate', 5, 2)->default(0);
            $table->integer('response_time_avg')->nullable();
            $table->boolean('is_accepting_orders')->default(true);
            $table->integer('profile_completeness')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        // GIN index for JSONB array searches on specializations
        DB::statement('CREATE INDEX profiles_specializations_gin ON profiles USING GIN (specializations)');
    }

    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
