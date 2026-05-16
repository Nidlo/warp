<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blueprint_draft_revisions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('blueprint_draft_id')
                ->constrained('blueprint_drafts')->cascadeOnDelete();

            // Who made this revision + which side. Append-only history: every
            // create/revise writes one row so the full back-and-forth is
            // reconstructable (and the FE can render a diff timeline later).
            $table->foreignUuid('author_id')->constrained('users')->cascadeOnDelete();
            $table->string('author_role', 16); // client | designer (DraftParty)

            $table->jsonb('blueprint'); // full snapshot at this revision
            $table->integer('budget_min')->nullable(); // pesewas
            $table->integer('budget_max')->nullable(); // pesewas
            $table->date('proposed_deadline')->nullable();

            // "Here's what I changed and why" - the collaboration message.
            $table->text('message')->nullable();

            $table->timestamp('created_at')->nullable();

            $table->index(['blueprint_draft_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_draft_revisions');
    }
};
