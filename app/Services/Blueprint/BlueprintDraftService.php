<?php

declare(strict_types=1);

namespace App\Services\Blueprint;

use App\Enums\BlueprintDraftStatus;
use App\Enums\DraftParty;
use App\Enums\OrderStatus;
use App\Models\BlueprintDraft;
use App\Models\BlueprintDraftRevision;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * State machine for the pre-order blueprint-draft collaboration loop.
 *
 * create -> shared -> (revise <-> revised) -> accepted -> converted
 *                                   \-> withdrawn / declined (terminal)
 *
 * Every mutating method authorizes the actor as one of the two draft
 * parties server-side and enforces turn ownership; nothing trusts a
 * client-supplied role or status. Conversion delegates blueprint
 * validation + Order creation to the SAME path direct orders use
 * (BlueprintValidator + Order::create), so a converted draft is
 * indistinguishable from a directly-placed order downstream.
 */
class BlueprintDraftService
{
    public function __construct(
        private readonly BlueprintValidator $blueprintValidator,
    ) {}

    /**
     * Originate a draft. Either side may start it: a client proposing a
     * garment, or a designer pitching a design to a client. The initiator
     * has implicitly "sent" it, so it lands in `shared` with the turn on
     * the other party.
     *
     * @param  array<string, mixed>  $blueprint
     */
    public function create(
        User $initiator,
        DraftParty $initiatorRole,
        string $counterpartyId,
        array $blueprint,
        ?int $budgetMin = null,
        ?int $budgetMax = null,
        ?string $proposedDeadline = null,
        ?string $message = null,
    ): BlueprintDraft {
        $counterparty = User::find($counterpartyId);

        if ($counterparty === null) {
            throw ValidationException::withMessages([
                'counterpartyId' => ['The other party could not be found.'],
            ]);
        }

        if ($initiatorRole === DraftParty::Designer) {
            // A designer originating a pitch must actually be a designer.
            if (! $initiator->isDesigner()) {
                throw ValidationException::withMessages([
                    'initiatorRole' => ['Only a designer can originate a designer pitch.'],
                ]);
            }
            $designerId = $initiator->id;
            $clientId = $counterparty->id;
        } else {
            // Client-originated: the counterparty must be a designer.
            $designerProfile = DesignerProfile::where('user_id', $counterparty->id)->first();
            if ($designerProfile === null) {
                throw ValidationException::withMessages([
                    'counterpartyId' => ['You can only draft a blueprint with a designer.'],
                ]);
            }
            $clientId = $initiator->id;
            $designerId = $counterparty->id;
        }

        return DB::transaction(function () use (
            $initiator, $initiatorRole, $clientId, $designerId,
            $blueprint, $budgetMin, $budgetMax, $proposedDeadline, $message
        ): BlueprintDraft {
            $draft = BlueprintDraft::create([
                'initiator_id' => $initiator->id,
                'initiator_role' => $initiatorRole,
                'client_id' => $clientId,
                'designer_id' => $designerId,
                'blueprint' => $blueprint,
                'budget_min' => $budgetMin,
                'budget_max' => $budgetMax,
                'proposed_deadline' => $proposedDeadline,
                'status' => BlueprintDraftStatus::Shared,
                'current_turn' => $initiatorRole->opposite(),
            ]);

            $this->recordRevision($draft, $initiator->id, $initiatorRole, $message);

            return $draft;
        });
    }

    /**
     * Snapshot an active order into a new BlueprintDraft because the
     * parties have paused it to renegotiate. The pauser becomes the
     * draft initiator; the ball lands on the OTHER party (whose move
     * it now is to edit, leave, or resume). The new draft is linked
     * back to the source order via paused_from_order_id so the
     * resume path can fold it back into the SAME order without
     * losing payments, materials, or history.
     */
    public function createForPausedOrder(
        Order $order,
        User $pauser,
        ?string $reason = null,
    ): BlueprintDraft {
        $pauserParty = match (true) {
            (string) $order->client_id === (string) $pauser->id => DraftParty::Client,
            (string) $order->designer_id === (string) $pauser->id => DraftParty::Designer,
            default => throw ValidationException::withMessages([
                'orderId' => ['You are not a participant on this order.'],
            ]),
        };

        /** @var \Illuminate\Support\Carbon|null $deadline */
        $deadline = $order->deadline;

        return DB::transaction(function () use ($order, $pauser, $pauserParty, $deadline, $reason): BlueprintDraft {
            $draft = BlueprintDraft::create([
                'initiator_id' => $pauser->id,
                'initiator_role' => $pauserParty,
                'client_id' => $order->client_id,
                'designer_id' => $order->designer_id,
                'blueprint' => $order->blueprint,
                'budget_min' => $order->budget_min,
                'budget_max' => $order->budget_max,
                'proposed_deadline' => $deadline?->toDateString(),
                'status' => BlueprintDraftStatus::Shared,
                'current_turn' => $pauserParty->opposite(),
                'paused_from_order_id' => $order->id,
            ]);

            $this->recordRevision($draft, $pauser->id, $pauserParty, $reason);

            return $draft;
        });
    }

    /**
     * The party whose turn it is counters with edits. Flips the turn back
     * to the other side and moves the draft to `revised`.
     *
     * @param  array<string, mixed>  $blueprint
     */
    public function revise(
        BlueprintDraft $draft,
        User $actor,
        array $blueprint,
        ?int $budgetMin = null,
        ?int $budgetMax = null,
        ?string $proposedDeadline = null,
        ?string $message = null,
    ): BlueprintDraft {
        $party = $this->authorizeParty($draft, $actor);
        $this->assertOpen($draft);
        $this->assertActorTurn($draft, $party);

        return DB::transaction(function () use (
            $draft, $actor, $party, $blueprint, $budgetMin, $budgetMax, $proposedDeadline, $message
        ): BlueprintDraft {
            $draft->update([
                'blueprint' => $blueprint,
                'budget_min' => $budgetMin ?? $draft->budget_min,
                'budget_max' => $budgetMax ?? $draft->budget_max,
                'proposed_deadline' => $proposedDeadline ?? $draft->proposed_deadline?->toDateString(),
                'status' => BlueprintDraftStatus::Revised,
                'current_turn' => $party->opposite(),
            ]);

            $this->recordRevision($draft, $actor->id, $party, $message);

            return $draft->refresh();
        });
    }

    /**
     * The party whose turn it is accepts the current revision as-is. No
     * further edits; the draft is now convertible.
     */
    public function accept(BlueprintDraft $draft, User $actor): BlueprintDraft
    {
        $party = $this->authorizeParty($draft, $actor);
        $this->assertOpen($draft);
        $this->assertActorTurn($draft, $party);

        $draft->update(['status' => BlueprintDraftStatus::Accepted]);

        return $draft->refresh();
    }

    /**
     * Convert an accepted draft into a real pending Order. Reuses the
     * exact validation + creation path direct orders use. The self-deal
     * guard lives HERE (not at draft creation) and only blocks a true
     * same-person deal - a designer authoring a pitch is legitimate right
     * up until it would resolve to client === designer.
     */
    public function convert(BlueprintDraft $draft, User $actor): Order
    {
        $this->authorizeParty($draft, $actor);

        if ($draft->status !== BlueprintDraftStatus::Accepted) {
            throw ValidationException::withMessages([
                'draftId' => ['Only an accepted draft can be converted to an order.'],
            ]);
        }

        if ((string) $draft->client_id === (string) $draft->designer_id) {
            throw ValidationException::withMessages([
                'draftId' => ['You cannot place an order with yourself.'],
            ]);
        }

        $blueprint = $draft->blueprint;
        $blueprint['budget_min'] = $draft->budget_min;
        $blueprint['budget_max'] = $draft->budget_max;
        $blueprint['deadline'] = $draft->proposed_deadline?->toDateString();

        // Same DB-backed validation a direct createOrder runs.
        $this->blueprintValidator->validate($blueprint);

        $deadline = Carbon::parse($blueprint['deadline']);
        $rushThreshold = config('blueprint.validation.rush_threshold_days');
        $isRush = now()->diffInDays($deadline) < $rushThreshold;

        return DB::transaction(function () use ($draft, $deadline, $isRush): Order {
            $order = Order::create([
                'client_id' => $draft->client_id,
                'designer_id' => $draft->designer_id,
                'blueprint' => $draft->blueprint,
                'status' => OrderStatus::Pending,
                'budget_min' => $draft->budget_min,
                'budget_max' => $draft->budget_max,
                'deadline' => $deadline,
                'is_rush' => $isRush,
            ]);

            $draft->update([
                'status' => BlueprintDraftStatus::Converted,
                'converted_order_id' => $order->id,
            ]);

            return $order;
        });
    }

    /**
     * Initiator pulls the draft before agreement.
     */
    public function withdraw(BlueprintDraft $draft, User $actor): BlueprintDraft
    {
        $this->authorizeParty($draft, $actor);
        $this->assertOpen($draft);

        if ((string) $draft->initiator_id !== (string) $actor->id) {
            throw ValidationException::withMessages([
                'draftId' => ['Only the party who started the draft can withdraw it.'],
            ]);
        }

        $draft->update(['status' => BlueprintDraftStatus::Withdrawn]);

        return $draft->refresh();
    }

    /**
     * The non-initiating party rejects the draft outright.
     */
    public function decline(BlueprintDraft $draft, User $actor): BlueprintDraft
    {
        $this->authorizeParty($draft, $actor);
        $this->assertOpen($draft);

        if ((string) $draft->initiator_id === (string) $actor->id) {
            throw ValidationException::withMessages([
                'draftId' => ['The initiator cannot decline their own draft; withdraw it instead.'],
            ]);
        }

        $draft->update(['status' => BlueprintDraftStatus::Declined]);

        return $draft->refresh();
    }

    private function authorizeParty(BlueprintDraft $draft, User $actor): DraftParty
    {
        $party = $draft->partyFor((string) $actor->id);

        if ($party === null) {
            throw ValidationException::withMessages([
                'draftId' => ['You are not a participant on this draft.'],
            ]);
        }

        return $party;
    }

    private function assertOpen(BlueprintDraft $draft): void
    {
        if (! $draft->status->isOpen()) {
            throw ValidationException::withMessages([
                'draftId' => ["This draft is {$draft->status->value} and can no longer change."],
            ]);
        }
    }

    private function assertActorTurn(BlueprintDraft $draft, DraftParty $party): void
    {
        if ($draft->current_turn !== $party) {
            throw ValidationException::withMessages([
                'draftId' => ['It is the other party\'s turn to respond.'],
            ]);
        }
    }

    private function recordRevision(
        BlueprintDraft $draft,
        string $authorId,
        DraftParty $authorRole,
        ?string $message,
    ): void {
        BlueprintDraftRevision::create([
            'blueprint_draft_id' => $draft->id,
            'author_id' => $authorId,
            'author_role' => $authorRole,
            'blueprint' => $draft->blueprint,
            'budget_min' => $draft->budget_min,
            'budget_max' => $draft->budget_max,
            'proposed_deadline' => $draft->proposed_deadline?->toDateString(),
            'message' => $message,
        ]);
    }
}
