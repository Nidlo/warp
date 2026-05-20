<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Email twin of client_phone. Lets a designer create an order
            // for a client who only has an email (social-login users, or
            // anyone the designer hasn't taken a phone for). When that
            // email is later attached to a real users.email, the orphan
            // claims via AuthService::linkOrdersByEmail - same pattern as
            // the phone flow.
            $table->string('client_email', 255)->nullable()->after('client_name');
        });

        // Functional lower(email) index so case-insensitive lookups on a
        // big orders table stay an index scan instead of a sequential
        // scan. Postgres-specific; safe to skip on other drivers.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX orders_client_email_lower_index ON orders ((LOWER(client_email))) WHERE client_email IS NOT NULL');
        } else {
            Schema::table('orders', function (Blueprint $table) {
                $table->index('client_email');
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS orders_client_email_lower_index');
        } else {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropIndex(['client_email']);
            });
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('client_email');
        });
    }
};
