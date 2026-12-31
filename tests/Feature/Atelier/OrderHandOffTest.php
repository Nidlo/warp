<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\OrderStep;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\Atelier\OrderAssignmentService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const HAND_OFF_ASSIGN = 'mutation ($orderId: ID!, $userId: ID!, $instructions: String!, $stepId: ID, $stage: String) { assignOrder(orderId: $orderId, userId: $userId, instructions: $instructions, stepId: $stepId, stage: $stage) { id stepId stage handedFromId } }';
const HAND_OFF = 'mutation ($id: ID!, $toUserId: ID!, $note: String!) { handOffOrderAssignment(id: $id, toUserId: $toUserId, note: $note) { id assigneeId instructions stepId stage handedFromId } }';
const HAND_OFF_TO = 'query ($id: ID!) { order(id: $id) { handOffTo { userId name } } }';

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, true);

    $this->owner = handOffDesigner('Kente');
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->ama = handOffDesigner('Ama');
    handOffJoin($this->atelier, $this->ama, DefaultAtelierRole::Designer);
    $this->kofi = handOffDesigner('Kofi');
    handOffJoin($this->atelier, $this->kofi, DefaultAtelierRole::Designer);

    $this->client = User::factory()->client()->create();
    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->owner->id,
        'organization_id' => $this->atelier->id,
        'status' => 'sewing',
    ]);
    $this->context = 'organization:'.$this->atelier->id;
});

it('assigns one of Nidlo\'s stages', function (): void {
    $row = handOffGql($this->owner, HAND_OFF_ASSIGN, [
        'orderId' => $this->order->id, 'userId' => $this->ama->id, 'instructions' => 'Sew it', 'stage' => 'sewing',
    ], $this->context)->assertJsonMissingPath('errors')->json('data.assignOrder');

    expect($row['stage'])->toBe('sewing')->and($row['stepId'])->toBeNull();
});

it('assigns one of the order\'s own stages and refuses a step from another order', function (): void {
    [$sew] = handOffSteps($this->order);
    $other = Order::factory()->create(['designer_id' => $this->owner->id, 'organization_id' => $this->atelier->id, 'status' => 'sewing']);
    [$otherSew] = handOffSteps($other);

    $row = handOffGql($this->owner, HAND_OFF_ASSIGN, [
        'orderId' => $this->order->id, 'userId' => $this->ama->id, 'instructions' => 'Sew it', 'stepId' => $sew->id,
    ], $this->context)->assertJsonMissingPath('errors')->json('data.assignOrder');
    expect($row['stepId'])->toBe($sew->id)->and($row['stage'])->toBeNull();

    expect(handOffGql($this->owner, HAND_OFF_ASSIGN, [
        'orderId' => $this->order->id, 'userId' => $this->kofi->id, 'instructions' => 'Sew it', 'stepId' => $otherSew->id,
    ], $this->context)->json('errors.0.message'))->toBe(OrderAssignmentService::UNKNOWN_STAGE);
});

it('hands the next stage off with a note, moves the order on and notifies the receiver', function (): void {
    [$sew, $bead] = handOffSteps($this->order);
    $ama = handOffAssign($this->order, $this->ama, $this->owner, ['step_id' => $sew->id]);

    $row = handOffGql($this->ama, HAND_OFF, ['id' => $ama->id, 'toUserId' => $this->kofi->id, 'note' => 'Hem is pinned'], $this->context)
        ->assertJsonMissingPath('errors')
        ->json('data.handOffOrderAssignment');

    expect($row['assigneeId'])->toBe($this->kofi->id)
        ->and($row['stepId'])->toBe($bead->id)
        ->and($row['handedFromId'])->toBe($ama->id)
        ->and($row['instructions'])->toBe('Hem is pinned');

    $order = $this->order->refresh();
    expect($order->status)->toBe(OrderStatus::Finishing)
        ->and($order->current_step_id)->toBe($bead->id)
        ->and($ama->refresh()->released_at)->not->toBeNull();

    $update = $order->updates()->where('step_id', $bead->id)->sole();
    expect($update->notes)->toBeNull()->and($update->updated_by)->toBe($this->ama->id);

    $notification = $this->kofi->notifications()->sole();
    expect($notification->type)->toBe(NotificationType::OrderAssigned)
        ->and($notification->title)->toBe('Bead handed to you')
        ->and($notification->body)->toBe('Ama: Hem is pinned');

    expect(AuditLog::query()->where('action', 'atelier.order_handed_off')->sole()->metadata)
        ->toMatchArray(['order_id' => $this->order->id, 'user_id' => $this->kofi->id]);
});

it('hands off on Nidlo\'s stages', function (): void {
    $ama = handOffAssign($this->order, $this->ama, $this->owner, ['stage' => 'sewing']);

    $row = handOffGql($this->ama, HAND_OFF, ['id' => $ama->id, 'toUserId' => $this->kofi->id, 'note' => 'Done'], $this->context)
        ->assertJsonMissingPath('errors')
        ->json('data.handOffOrderAssignment');

    expect($row['stage'])->toBe('finishing')
        ->and($this->order->refresh()->status)->toBe(OrderStatus::Finishing)
        ->and($this->kofi->notifications()->sole()->title)->toBe('Finishing handed to you');
});

it('refuses a hand-off from someone not on the current stage', function (): void {
    $ama = handOffAssign($this->order, $this->ama, $this->owner, ['stage' => 'sewing']);
    $whole = handOffAssign($this->order, $this->kofi, $this->owner, []);

    expect(handOffGql($this->kofi, HAND_OFF, ['id' => $ama->id, 'toUserId' => $this->kofi->id, 'note' => 'Mine'], $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::NOT_ON_STAGE);
    expect(handOffGql($this->kofi, HAND_OFF, ['id' => $whole->id, 'toUserId' => $this->ama->id, 'note' => 'Mine'], $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::NOT_ON_STAGE);
    expect($this->order->refresh()->status)->toBe(OrderStatus::Sewing);
});

it('refuses a hand-off once the stage has moved on', function (): void {
    $ama = handOffAssign($this->order, $this->ama, $this->owner, ['stage' => 'cutting']);

    expect(handOffGql($this->ama, HAND_OFF, ['id' => $ama->id, 'toUserId' => $this->kofi->id, 'note' => 'Late'], $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::NOT_ON_STAGE);
    expect($ama->refresh()->released_at)->toBeNull();
});

it('refuses a hand-off at the last stage', function (): void {
    $this->order->update(['status' => 'ready']);
    $ama = handOffAssign($this->order, $this->ama, $this->owner, ['stage' => 'ready']);

    expect(handOffGql($this->ama, HAND_OFF, ['id' => $ama->id, 'toUserId' => $this->kofi->id, 'note' => 'Done'], $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::LAST_STAGE);
});

it('refuses a receiver outside the atelier or without a designer profile', function (): void {
    $ama = handOffAssign($this->order, $this->ama, $this->owner, ['stage' => 'sewing']);
    $outsider = handOffDesigner('Esi');
    $pa = User::factory()->create(['first_name' => 'Efua']);
    handOffJoin($this->atelier, $pa, DefaultAtelierRole::Pa);

    expect(handOffGql($this->ama, HAND_OFF, ['id' => $ama->id, 'toUserId' => $outsider->id, 'note' => 'Go'], $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::NOT_MEMBER);
    expect(handOffGql($this->ama, HAND_OFF, ['id' => $ama->id, 'toUserId' => $pa->id, 'note' => 'Go'], $this->context)->json('errors.0.extensions.code'))
        ->toBe(OrderAssignmentService::NEEDS_DESIGNER_PROFILE);
    expect($this->order->refresh()->status)->toBe(OrderStatus::Sewing);
});

it('lists who to hand off to only for the person on the current stage', function (): void {
    handOffAssign($this->order, $this->ama, $this->owner, ['stage' => 'sewing']);

    expect(handOffGql($this->ama, HAND_OFF_TO, ['id' => $this->order->id], $this->context)->json('data.order.handOffTo'))
        ->toEqualCanonicalizing([
            ['userId' => $this->owner->id, 'name' => 'Kente'],
            ['userId' => $this->kofi->id, 'name' => 'Kofi'],
        ]);
    expect(handOffGql($this->kofi, HAND_OFF_TO, ['id' => $this->order->id], $this->context)->json('data.order.handOffTo'))->toBe([]);
    expect(handOffGql($this->owner, HAND_OFF_TO, ['id' => $this->order->id], $this->context)->json('data.order.handOffTo'))->toBe([]);
});

it('lets an outside collaborator on the stage hand off to a member', function (): void {
    $esi = handOffDesigner('Esi');
    $row = handOffAssign($this->order, $esi, $this->owner, ['stage' => 'sewing']);

    expect(handOffGql($esi, HAND_OFF_TO, ['id' => $this->order->id], 'designer')->json('data.order.handOffTo.*.name'))
        ->toContain('Kofi');

    handOffGql($esi, HAND_OFF, ['id' => $row->id, 'toUserId' => $this->kofi->id, 'note' => 'Over to you'], 'designer')
        ->assertJsonMissingPath('errors');
    expect($this->order->refresh()->status)->toBe(OrderStatus::Finishing);
});

function handOffDesigner(string $name): User
{
    $user = User::factory()->designer()->create(['first_name' => $name]);
    DesignerProfile::factory()->create(['user_id' => $user->id, 'display_name' => $name]);

    return $user->refresh();
}

function handOffJoin(Organization $atelier, User $user, DefaultAtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $atelier->defaultRole($role)->id,
        'joined_at' => now(),
    ]);
}

/**
 * Sew then Bead, with the order at Sew.
 *
 * @return array{OrderStep, OrderStep}
 */
function handOffSteps(Order $order): array
{
    $sew = $order->steps()->create(['name' => 'Sew', 'position' => 1, 'maps_to' => 'sewing']);
    $bead = $order->steps()->create(['name' => 'Bead', 'position' => 2, 'maps_to' => 'finishing']);
    $order->update(['current_step_id' => $sew->id]);

    return [$sew, $bead];
}

/**
 * @param  array<string, string>  $stage
 */
function handOffAssign(Order $order, User $assignee, User $by, array $stage): OrderAssignment
{
    return $order->assignments()->create([
        'user_id' => $assignee->id,
        'assigned_by' => $by->id,
        'instructions' => 'Work',
        ...$stage,
    ]);
}

/**
 * @param  array<string, mixed>  $variables
 */
function handOffGql(User $user, string $query, array $variables, string $context): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'web')
        ->withHeaders([
            'Referer' => 'http://localhost:3000/',
            'Origin' => 'http://localhost:3000',
            ResolveActiveContext::HEADER => $context,
        ])
        ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}
