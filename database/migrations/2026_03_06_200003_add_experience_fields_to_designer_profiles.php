<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('designer_profiles', function (Blueprint $table) {
            // Experience
            $table->unsignedSmallInteger('years_of_experience')->nullable()->after('equipment');
            $table->string('experience_level', 30)->nullable()->after('years_of_experience'); // beginner, intermediate, advanced, expert

            // Education & certifications
            $table->jsonb('certifications')->nullable()->after('experience_level');    // [{name, institution, year}]
            $table->jsonb('training')->nullable()->after('certifications');             // [{program, institution, year}]
            $table->jsonb('education')->nullable()->after('training');                  // [{degree, institution, year}]

            // Workshop/business details
            $table->string('workshop_name', 150)->nullable()->after('education');
            $table->string('workshop_address', 500)->nullable()->after('workshop_name');
            $table->decimal('workshop_lat', 10, 8)->nullable()->after('workshop_address');
            $table->decimal('workshop_lng', 11, 8)->nullable()->after('workshop_lat');

            // Languages spoken (for client matching)
            $table->jsonb('languages')->nullable()->after('workshop_lng');  // ["English", "Twi", "Ga", "Ewe"]

            // Social links
            $table->jsonb('social_links')->nullable()->after('languages'); // {instagram, tiktok, facebook, website}

            // Terms & verification
            $table->timestamp('terms_accepted_at')->nullable()->after('social_links');
        });
    }

    public function down(): void
    {
        Schema::table('designer_profiles', function (Blueprint $table) {
            $table->dropColumn([
                'years_of_experience',
                'experience_level',
                'certifications',
                'training',
                'education',
                'workshop_name',
                'workshop_address',
                'workshop_lat',
                'workshop_lng',
                'languages',
                'social_links',
                'terms_accepted_at',
            ]);
        });
    }
};
