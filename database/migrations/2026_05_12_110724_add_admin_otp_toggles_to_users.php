<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QA-AD-AUTH-004 (rev) — Snad replaced the hard-enforced 2FA model with
 * a soft three-method cascade (TOTP > Email OTP > SMS OTP). These two
 * booleans let an admin opt into the alternative second factors from
 * /admin/profile/2fa without enrolling TOTP. Defaults are false so
 * existing admins are unaffected by the migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('admin_email_otp_enabled')->default(false)->after('two_factor_confirmed_at');
            $table->boolean('admin_sms_otp_enabled')->default(false)->after('admin_email_otp_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['admin_email_otp_enabled', 'admin_sms_otp_enabled']);
        });
    }
};
