<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An order can now have a team-only thread next to the client thread.
 * A team thread has no client, so client_id becomes nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('kind')->default('client')->after('order_id');
            $table->uuid('client_id')->nullable()->change();
            $table->dropUnique(['order_id']);
            $table->unique(['order_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropUnique(['order_id', 'kind']);
        });

        \App\Models\Conversation::query()->where('kind', 'team')->delete();

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('kind');
            $table->uuid('client_id')->nullable(false)->change();
            $table->unique('order_id');
        });
    }
};
