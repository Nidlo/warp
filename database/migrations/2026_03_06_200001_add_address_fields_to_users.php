<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Structured address from reverse geocoding
            $table->string('address_line', 255)->nullable()->after('city');
            $table->string('region', 100)->nullable()->after('address_line');
            $table->string('postal_code', 20)->nullable()->after('region');
            $table->string('formatted_address', 500)->nullable()->after('postal_code');

            // Email for clients who sign up via phone
            // (already exists but adding index for faster lookups)

            // Referral tracking
            $table->string('referral_source', 100)->nullable()->after('trust_level');
            $table->string('referral_code', 50)->nullable()->after('referral_source');

            // Terms acceptance
            $table->timestamp('terms_accepted_at')->nullable()->after('deactivated_at');

            $table->index('region');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['region']);
            $table->dropColumn([
                'address_line',
                'region',
                'postal_code',
                'formatted_address',
                'referral_source',
                'referral_code',
                'terms_accepted_at',
            ]);
        });
    }
};
