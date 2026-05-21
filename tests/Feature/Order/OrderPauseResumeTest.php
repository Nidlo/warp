<?php

declare(strict_types=1);

use App\Enums\BlueprintDraftStatus;
use App\Enums\DraftParty;
use App\Enums\OrderStatus;
use App\Models\BlueprintDraft;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use App\Services\Order\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->orders = app(OrderService::class);
});

function pauseTestActors(): array
{
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'is_accepting_orders' => true,
    ]);

    return [$client, $designer];
}

function pauseTestOrder(User $client, User $designer, OrderStatus $status): Order
{
    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => $status,
        'deadline' => now()->addDays(21),
        'budget_min' => 15000,
        'budget_max' => 50000,
        'blueprint' => [
            'garment_type' => 'dress',
            'occasion' => 'wedding',
            'fabric_type' => 'lace',
        ],
    ]);
}

it('pauses a confirmed order and snapshots it to a draft', function (): void {
    [$client, $designer] = pauseTestActors();
    $order = pauseTestOrder($client, $designer, OrderStatus::Confirmed);

    $draft = $this->orders->pause($order, $client, 'Need to push by a month.');

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Paused)
        ->and($draft)->toBeInstanceOf(BlueprintDraft::class)
        ->and($draft->paused_from_order_id)->toBe($order->id)
        ->and($draft->initiator_role)->toBe(DraftParty::Client)
        ->and($draft->current_turn)->toBe(DraftParty::Designer)
        ->and($draft->status)->toBe(BlueprintDraftStatus::Shared)
        ->and($draft->budget_min)->toBe(15000)
        ->and($draft->budget_max)->toBe(50000)
        ->and($draft->revisions()->count())->toBe(1)
        ->and($draft->revisions()->first()->message)->toBe('Need to push by a month.');

    expect($order->updates()->where('to_status', OrderStatus::Paused->value)->exists())->toBeTrue();
});

it('pauses an order in fabric_ready status', function (): void {
    [$client, $designer] = pauseTestActors();
    $order = pauseTestOrder($client, $designer, OrderStatus::FabricReady);

    $draft = $this->orders->pause($order, $designer, 'Awaiting supplier restock.');

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Paused)
        ->and($draft->initiator_role)->toBe(DraftParty::Designer)
        ->and($draft->current_turn)->toBe(DraftParty::Client);
});

it('rejects pausing an order that has reached cutting', function (): void {
    [$client, $designer] = pauseTestActors();
    $order = pauseTestOrder($client, $designer, OrderStatus::Cutting);

    expect(fn () => $this->orders->pause($order, $designer, 'Too late?'))
        ->toThrow(ValidationException::class, 'cutting');

    expect($order->refresh()->status)->toBe(OrderStatus::Cutting);
});

it('rejects pausing by a user who is not a participant on the order', function (): void {
    [$client, $designer] = pauseTestActors();
    $stranger = User::factory()->client()->create();
    $order = pauseTestOrder($client, $designer, OrderStatus::Confirmed);

    expect(fn () => $this->orders->pause($order, $stranger, 'Not my order.'))
        ->toThrow(ValidationException::class);

    expect($order->refresh()->status)->toBe(OrderStatus::Confirmed);
});

it('rejects pausing without a non-empty reason', function (): void {
    [$client, $designer] = pauseTestActors();
    $order = pauseTestOrder($client, $designer, OrderStatus::Confirmed);

    expect(fn () => $this->orders->pause($order, $client, '   '))
        ->toThrow(ValidationException::class, 'reason');
});

it('resumes a paused order with a fresh deadline and marks the draft converted', function (): void {
    [$client, $designer] = pauseTestActors();
    $order = pauseTestOrder($client, $designer, OrderStatus::Confirmed);
    $draft = $this->orders->pause($order, $client, 'Postponed.');

    $newDeadline = now()->addDays(60)->toDateString();
    $order = $this->orders->resume($order->refresh(), $designer, $newDeadline);

    expect($order->status)->toBe(OrderStatus::Confirmed)
        ->and($order->deadline->toDateString())->toBe($newDeadline);

    $draft->refresh();
    expect($draft->status)->toBe(BlueprintDraftStatus::Converted)
        ->and($draft->converted_order_id)->toBe($order->id);
});

it('applies blueprint and budget overrides supplied to resume', function (): void {
    [$client, $designer] = pauseTestActors();
    $order = pauseTestOrder($client, $designer, OrderStatus::Confirmed);
    $this->orders->pause($order, $client, 'Postponed.');

    $newDeadline = now()->addDays(45)->toDateString();
    $newBlueprint = [
        'garment_type' => 'dress',
        'occasion' => 'wedding',
        'fabric_type' => 'silk', // changed
    ];

    $order = $this->orders->resume(
        order: $order->refresh(),
        actor: $designer,
        newDeadline: $newDeadline,
        blueprint: $newBlueprint,
        budgetMin: 20000,
        budgetMax: 80000,
    );

    expect($order->blueprint['fabric_type'])->toBe('silk')
        ->and($order->budget_min)->toBe(20000)
        ->and($order->budget_max)->toBe(80000);
});

it('rejects resume on an order that is not paused', function (): void {
    [$client, $designer] = pauseTestActors();
    $order = pauseTestOrder($client, $designer, OrderStatus::Confirmed);

    expect(fn () => $this->orders->resume($order, $designer, now()->addDays(30)->toDateString()))
        ->toThrow(ValidationException::class);
});

it('rejects resume with a past deadline', function (): void {
    [$client, $designer] = pauseTestActors();
    $order = pauseTestOrder($client, $designer, OrderStatus::Confirmed);
    $this->orders->pause($order, $client, 'Postponed.');

    expect(fn () => $this->orders->resume(
        $order->refresh(),
        $designer,
        now()->subDays(1)->toDateString()
    ))->toThrow(ValidationException::class, 'future');
});

it('allows a pause-resume-pause cycle (new draft each time)', function (): void {
    [$client, $designer] = pauseTestActors();
    $order = pauseTestOrder($client, $designer, OrderStatus::Confirmed);

    $firstDraft = $this->orders->pause($order, $client, 'First pause.');
    $this->orders->resume($order->refresh(), $designer, now()->addDays(30)->toDateString());
    $secondDraft = $this->orders->pause($order->refresh(), $designer, 'Second pause.');

    expect($firstDraft->id)->not->toBe($secondDraft->id)
        ->and($firstDraft->refresh()->status)->toBe(BlueprintDraftStatus::Converted)
        ->and($secondDraft->status)->toBe(BlueprintDraftStatus::Shared)
        ->and($order->refresh()->status)->toBe(OrderStatus::Paused);
});
