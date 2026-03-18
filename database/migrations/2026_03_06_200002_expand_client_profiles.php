<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_profiles', function (Blueprint $table) {
            // Fashion interests (JSONB array of slugs, like designer specializations)
            $table->jsonb('fashion_interests')->nullable()->after('user_id');

            // Body type for better recommendations
            $table->string('body_type', 50)->nullable()->after('fashion_interests');

            // Preferred budget range (in pesewas)
            $table->unsignedInteger('budget_min')->nullable()->after('body_type');
            $table->unsignedInteger('budget_max')->nullable()->after('budget_min');

            // Gender preference for fashion
            $table->string('gender_preference', 20)->nullable()->after('budget_max');

            // Additional notes/preferences
            $table->text('style_notes')->nullable()->after('gender_preference');

            // GIN index for JSONB array searches
            $table->index('gender_preference');
        });
    }

    public function down(): void
    {
        Schema::table('client_profiles', function (Blueprint $table) {
            $table->dropIndex(['gender_preference']);
            $table->dropColumn([
                'fashion_interests',
                'body_type',
                'budget_min',
                'budget_max',
                'gender_preference',
                'style_notes',
            ]);
        });
    }
};
