<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Payment gateway provider (moolre, paystack)
            $table->string('provider', 20)->default('moolre')->after('reference');

            // Moolre OTP session ID for first-time payers
            $table->string('session_id', 100)->nullable()->after('provider_status');

            $table->index('provider');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['provider']);
            $table->dropColumn(['provider', 'session_id']);
        });
    }
};
