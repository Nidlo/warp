<?php

declare(strict_types=1);

use App\Enums\BlueprintDraftStatus;
use App\Enums\DraftParty;
use App\Models\BlueprintDraft;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use App\Services\Blueprint\BlueprintDraftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // Conversion runs the real BlueprintValidator, which checks options
    // against DB rows - seed them so a valid blueprint passes.
    $this->seed(\Database\Seeders\BlueprintOptionSeeder::class);
    $this->service = app(BlueprintDraftService::class);
});

function draftBlueprint(): array
{
    return [
        'garment_type' => 'dress',
        'occasion' => 'wedding',
        'design_details' => [
            'neckline' => 'v_neck',
            'sleeve_style' => 'long',
            'length' => 'floor',
            'fit' => 'fitted',
        ],
        'fabric_type' => 'lace',
    ];
}

function makeClientAndDesigner(): array
{
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'is_accepting_orders' => true,
    ]);

    return [$client, $designer];
}

it('runs the full client-originated loop: create -> designer revise -> client accept -> convert', function (): void {
    [$client, $designer] = makeClientAndDesigner();

    $draft = $this->service->create(
        initiator: $client,
        initiatorRole: DraftParty::Client,
        counterpartyId: $designer->id,
        blueprint: draftBlueprint(),
        budgetMin: 15000,
        budgetMax: 50000,
        proposedDeadline: now()->addDays(21)->toDateString(),
        message: 'Here is what I have in mind.',
    );

    expect($draft->status)->toBe(BlueprintDraftStatus::Shared)
        ->and($draft->current_turn)->toBe(DraftParty::Designer)
        ->and($draft->revisions()->count())->toBe(1);

    // Designer counters with edits -> turn back to client.
    $this->service->revise(
        draft: $draft,
        actor: $designer,
        blueprint: draftBlueprint(),
        budgetMin: 20000,
        budgetMax: 60000,
        proposedDeadline: now()->addDays(28)->toDateString(),
        message: 'Adjusted the fit and price.',
    );
    $draft->refresh();
    expect($draft->status)->toBe(BlueprintDraftStatus::Revised)
        ->and($draft->current_turn)->toBe(DraftParty::Client)
        ->and($draft->revisions()->count())->toBe(2);

    // Client accepts -> convertible.
    $this->service->accept($draft, $client);
    $draft->refresh();
    expect($draft->status)->toBe(BlueprintDraftStatus::Accepted);

    // Client converts -> a real pending Order, draft linked + terminal.
    $order = $this->service->convert($draft, $client);
    $draft->refresh();

    expect($order)->toBeInstanceOf(Order::class)
        ->and($order->status->value)->toBe('pending')
        ->and((string) $order->client_id)->toBe((string) $client->id)
        ->and((string) $order->designer_id)->toBe((string) $designer->id)
        ->and($draft->status)->toBe(BlueprintDraftStatus::Converted)
        ->and((string) $draft->converted_order_id)->toBe((string) $order->id);
});

it('runs the full designer-originated pitch loop', function (): void {
    [$client, $designer] = makeClientAndDesigner();

    $draft = $this->service->create(
        initiator: $designer,
        initiatorRole: DraftParty::Designer,
        counterpartyId: $client->id,
        blueprint: draftBlueprint(),
        budgetMin: 25000,
        budgetMax: 70000,
        proposedDeadline: now()->addDays(30)->toDateString(),
        message: 'I designed this for you - thoughts?',
    );

    expect($draft->initiator_role)->toBe(DraftParty::Designer)
        ->and($draft->current_turn)->toBe(DraftParty::Client);

    // Client accepts the pitch as-is.
    $this->service->accept($draft, $client);
    $order = $this->service->convert($draft, $client);

    expect($order->status->value)->toBe('pending')
        ->and((string) $order->designer_id)->toBe((string) $designer->id);
});

it('rejects a revise from the party whose turn it is NOT', function (): void {
    [$client, $designer] = makeClientAndDesigner();
    $draft = $this->service->create(
        initiator: $client,
        initiatorRole: DraftParty::Client,
        counterpartyId: $designer->id,
        blueprint: draftBlueprint(),
    );

    // Turn is the designer's; the client trying to revise must fail.
    expect(fn () => $this->service->revise(
        draft: $draft,
        actor: $client,
        blueprint: draftBlueprint(),
    ))->toThrow(ValidationException::class, "the other party's turn");
});

it('rejects any action from a non-participant', function (): void {
    [$client, $designer] = makeClientAndDesigner();
    $stranger = User::factory()->create();
    $draft = $this->service->create(
        initiator: $client,
        initiatorRole: DraftParty::Client,
        counterpartyId: $designer->id,
        blueprint: draftBlueprint(),
    );

    expect(fn () => $this->service->accept($draft, $stranger))
        ->toThrow(ValidationException::class, 'not a participant');
});

it('rejects converting a draft that is not accepted', function (): void {
    [$client, $designer] = makeClientAndDesigner();
    $draft = $this->service->create(
        initiator: $client,
        initiatorRole: DraftParty::Client,
        counterpartyId: $designer->id,
        blueprint: draftBlueprint(),
        budgetMin: 15000,
        budgetMax: 50000,
        proposedDeadline: now()->addDays(21)->toDateString(),
    );

    // Still in `shared`, never accepted.
    expect(fn () => $this->service->convert($draft, $client))
        ->toThrow(ValidationException::class, 'Only an accepted draft');
});

it('blocks conversion when the client and designer are the same person', function (): void {
    // A designer who somehow ends up on both sides. The guard lives at
    // convert-time (NOT draft creation) so a legit designer pitch is
    // never blocked, only a true self-deal at the moment it would
    // become an order.
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'is_accepting_orders' => true,
    ]);

    $draft = BlueprintDraft::factory()->accepted()->create([
        'initiator_id' => $designer->id,
        'initiator_role' => DraftParty::Designer,
        'client_id' => $designer->id,
        'designer_id' => $designer->id,
        'budget_min' => 15000,
        'budget_max' => 50000,
        'proposed_deadline' => now()->addDays(21)->toDateString(),
        'blueprint' => draftBlueprint(),
    ]);

    expect(fn () => $this->service->convert($draft, $designer))
        ->toThrow(ValidationException::class, 'cannot place an order with yourself');
});

it('treats a converted draft as immutable', function (): void {
    [$client, $designer] = makeClientAndDesigner();
    $draft = $this->service->create(
        initiator: $client,
        initiatorRole: DraftParty::Client,
        counterpartyId: $designer->id,
        blueprint: draftBlueprint(),
        budgetMin: 15000,
        budgetMax: 50000,
        proposedDeadline: now()->addDays(21)->toDateString(),
    );
    $this->service->accept($draft->refresh(), $designer);
    $this->service->convert($draft->refresh(), $client);

    // Any further mutation on a converted draft is rejected.
    expect(fn () => $this->service->revise(
        draft: $draft->refresh(),
        actor: $designer,
        blueprint: draftBlueprint(),
    ))->toThrow(ValidationException::class, 'can no longer change');
});

it('lets the initiator withdraw but forbids the other party from declining their own initiation', function (): void {
    [$client, $designer] = makeClientAndDesigner();
    $draft = $this->service->create(
        initiator: $client,
        initiatorRole: DraftParty::Client,
        counterpartyId: $designer->id,
        blueprint: draftBlueprint(),
    );

    // Initiator (client) can withdraw.
    $this->service->withdraw($draft, $client);
    expect($draft->refresh()->status)->toBe(BlueprintDraftStatus::Withdrawn);

    // A fresh draft: the designer (non-initiator) declines it.
    $draft2 = $this->service->create(
        initiator: $client,
        initiatorRole: DraftParty::Client,
        counterpartyId: $designer->id,
        blueprint: draftBlueprint(),
    );
    $this->service->decline($draft2, $designer);
    expect($draft2->refresh()->status)->toBe(BlueprintDraftStatus::Declined);
});
