<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A payout account belongs to a user or to an atelier, never both and
 * never neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_accounts', function (Blueprint $table) {
            $table->uuid('user_id')->nullable()->change();
            $table->foreignUuid('organization_id')->nullable()->after('user_id')->constrained('organizations')->cascadeOnDelete();
            $table->unique(['organization_id', 'account_number', 'type']);
        });

        DB::statement('ALTER TABLE wallet_accounts ADD CONSTRAINT wallet_accounts_one_holder_check CHECK ((user_id IS NULL) <> (organization_id IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE wallet_accounts DROP CONSTRAINT IF EXISTS wallet_accounts_one_holder_check');
        DB::table('wallet_accounts')->whereNull('user_id')->delete();

        Schema::table('wallet_accounts', function (Blueprint $table) {
            $table->dropUnique(['organization_id', 'account_number', 'type']);
            $table->dropConstrainedForeignId('organization_id');
            $table->uuid('user_id')->nullable(false)->change();
        });
    }
};
