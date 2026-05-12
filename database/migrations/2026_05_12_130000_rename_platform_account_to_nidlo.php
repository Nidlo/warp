<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Rebrand: the singleton platform account row is the one
     * `PlatformAccount::resolve()` looks up by `name`. The model code now
     * uses 'Nidlo Platform'; without this migration, resolve() on existing
     * databases wouldn't find the old 'StitchHub Platform' row and would
     * insert a new one — leaving the original wallet (with its real
     * balance) orphaned. Update in place. Idempotent.
     */
    public function up(): void
    {
        DB::table('platform_accounts')
            ->where('name', 'StitchHub Platform')
            ->update(['name' => 'Nidlo Platform']);
    }

    public function down(): void
    {
        DB::table('platform_accounts')
            ->where('name', 'Nidlo Platform')
            ->update(['name' => 'StitchHub Platform']);
    }
};
