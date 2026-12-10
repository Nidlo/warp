<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QA-AD-LOOKUP-002 - Stores the activate-country wizard's prereq-checklist
 * response (payment_gateway / sms / legal answers + notes) under the
 * `prereq_checks` key. Other ad-hoc per-country flags can colocate here too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('countries', function (Blueprint $table): void {
            $table->jsonb('metadata')->default('{}')->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('countries', function (Blueprint $table): void {
            $table->dropColumn('metadata');
        });
    }
};
