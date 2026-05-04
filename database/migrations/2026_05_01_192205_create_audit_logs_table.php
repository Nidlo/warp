<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('actor_id')->constrained('users')->cascadeOnDelete();
            $table->string('action');                   // e.g. "designer.approved", "refund.issued"
            $table->string('subject_type')->nullable(); // Eloquent morph type
            $table->uuid('subject_id')->nullable();     // Eloquent morph id
            $table->jsonb('metadata')->default('{}');   // before/after snapshots, amounts, notes
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['actor_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
            $table->index('action');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
