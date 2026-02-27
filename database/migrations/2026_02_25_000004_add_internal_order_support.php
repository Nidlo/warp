<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Make client_id nullable for designer-created internal orders
            $table->foreignUuid('client_id')->nullable()->change();

            // Guest/walk-in client details
            $table->string('client_phone', 20)->nullable()->after('client_id');
            $table->string('client_name', 255)->nullable()->after('client_phone');
            $table->boolean('is_internal')->default(false)->after('is_rush');

            $table->index('client_phone');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['client_phone']);
            $table->dropColumn(['client_phone', 'client_name', 'is_internal']);
            $table->foreignUuid('client_id')->nullable(false)->change();
        });
    }
};
