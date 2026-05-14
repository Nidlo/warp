<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sprint 34 Phase D — optional reference-object size in cm. When the
     * user includes a known-size object in the photo (credit card ≈ 8.56cm
     * wide, A4 = 21cm, etc.), Fitscan calibrates pixel-to-cm directly from
     * the object instead of leaning on the user-typed height. Eliminates
     * the "I typed 170 but I'm actually 177" 4% scale error in one shot.
     *
     * decimal(5,2) covers anywhere up to ~999 cm with two decimal places —
     * plenty for any plausible reference object.
     */
    public function up(): void
    {
        Schema::table('measurement_scan_jobs', function (Blueprint $table) {
            $table->decimal('reference_object_cm', 5, 2)->nullable()->after('height_cm');
        });
    }

    public function down(): void
    {
        Schema::table('measurement_scan_jobs', function (Blueprint $table) {
            $table->dropColumn('reference_object_cm');
        });
    }
};
