<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persistable user height in centimetres. Captured once during the
     * first AI body scan (or wherever the FE collects it) and reused on
     * every subsequent scan so users don't have to re-type it. Fitscan
     * needs either height_cm or reference_object_cm to convert pixel
     * distances to real-world units - storing it on the user lets the
     * GraphQL `heightCm` arg stay optional.
     *
     * Unsigned smallint covers the realistic 50-250 cm range with room
     * to spare; null means "not yet captured".
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('height_cm')->nullable()->after('other_names');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('height_cm');
        });
    }
};
