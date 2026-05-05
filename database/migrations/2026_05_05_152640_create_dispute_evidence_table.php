<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispute_evidence', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('dispute_id')->constrained('disputes')->cascadeOnDelete();
            $table->foreignUuid('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('kind', 30); // 'image' | 'message_snapshot'
            $table->string('imagekit_url')->nullable();
            $table->string('imagekit_file_id')->nullable();

            // Frozen copy of the message at dispute time so admin sees what
            // was actually said even if the user later edits / deletes.
            $table->jsonb('message_snapshot')->nullable();

            $table->string('caption')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('dispute_id');
            $table->index('kind');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispute_evidence');
    }
};
