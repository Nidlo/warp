<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blueprint_drafts', function (Blueprint $table) {
            $table->uuid('id')->primary();

            // Who authored the draft + which side they are. A draft can be
            // client-originated ("here's what I want made") or
            // designer-originated ("I designed this for you"). initiator_role
            // records the side so the self-deal guard at conversion only
            // blocks a true same-person deal, not a designer's pitch.
            $table->foreignUuid('initiator_id')->constrained('users')->cascadeOnDelete();
            $table->string('initiator_role', 16); // client | designer (DraftParty)

            // The two parties. designer_id is always the designer side;
            // client_id is the client side. Both are registered users this
            // increment (walk-in / phone-only client is a later increment).
            $table->foreignUuid('client_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('designer_id')->constrained('users')->cascadeOnDelete();

            $table->jsonb('blueprint'); // same shape as orders.blueprint

            // Drafts are looser than orders: budget/deadline are optional
            // while brainstorming and only validated at conversion time.
            $table->integer('budget_min')->nullable(); // pesewas
            $table->integer('budget_max')->nullable(); // pesewas
            $table->date('proposed_deadline')->nullable();

            $table->string('status', 16)->default('draft'); // BlueprintDraftStatus
            $table->string('current_turn', 16); // client | designer (whose move)

            // Set when an accepted draft converts into a real Order.
            $table->foreignUuid('converted_order_id')->nullable()
                ->constrained('orders')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['client_id', 'status']);
            $table->index(['designer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_drafts');
    }
};
