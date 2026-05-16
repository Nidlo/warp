<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('designer_profiles', function (Blueprint $table) {
            // Per-designer public-profile visibility map. Keys are the
            // toggleable sections (bio, pricing, portfolio, experience,
            // stats, reviews_list, city, workshop); values are booleans.
            //
            // Nullable on purpose: a NULL map means "apply the
            // privacy-first defaults" (DesignerProfile::publicVisibility()
            // accessor), so existing rows need no backfill and a brand-new
            // designer is private-by-default for the sensitive sections
            // without writing anything. The owner always sees everything
            // regardless of this map; it only gates the public view.
            $table->jsonb('public_visibility')->nullable()->after('social_links');
        });
    }

    public function down(): void
    {
        Schema::table('designer_profiles', function (Blueprint $table) {
            $table->dropColumn('public_visibility');
        });
    }
};
