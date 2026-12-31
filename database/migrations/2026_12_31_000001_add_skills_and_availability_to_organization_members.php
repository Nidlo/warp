<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_members', function (Blueprint $table): void {
            $table->jsonb('skills')->nullable()->after('atelier_role_id');
            $table->string('availability', 10)->default('available')->after('skills');
            $table->date('away_until')->nullable()->after('availability');
        });
    }

    public function down(): void
    {
        Schema::table('organization_members', function (Blueprint $table): void {
            $table->dropColumn(['skills', 'availability', 'away_until']);
        });
    }
};
