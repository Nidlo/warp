<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atelier_roles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 60);
            $table->jsonb('permissions')->default('[]');
            $table->string('default_key', 20)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'name']);
            $table->unique(['organization_id', 'default_key']);
        });

        Schema::table('organization_members', function (Blueprint $table) {
            $table->dropColumn('role');
            $table->foreignUuid('atelier_role_id')->nullable()->after('user_id')
                ->constrained('atelier_roles');
        });
    }

    public function down(): void
    {
        Schema::table('organization_members', function (Blueprint $table) {
            $table->dropConstrainedForeignId('atelier_role_id');
            $table->string('role', 50)->default('member');
        });

        Schema::dropIfExists('atelier_roles');
    }
};
