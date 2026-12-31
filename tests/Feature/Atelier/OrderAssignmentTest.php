<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\NotificationType;
use App\GraphQL\Directives\FeatureDirective;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\AtelierRole;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\Atelier\OrderAssignmentService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const ASSIGN_ORDER = 'mutation ($orderId: ID!, $userId: ID!, $instructions: String!) { assignOrder(orderId: $orderId, userId: $userId, instructions: $instructions) { id assigneeId assigneeName assignedByName instructions releasedAt } }';
const RELEASE_ORDER = 'mutation ($id: ID!) { releaseOrderAssignment(id: $id) }';
const MY_WORK = '{ myWork { assigneeId instructions order { id } } }';

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, true);

    $this->owner = assignmentDesigner('Kente');
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->ama = assignmentDesigner('Ama');
    assignmentJoin($this->atelier, $this->ama, DefaultAtelierRole::Designer);
    $this->kofi = assignmentDesigner('Kofi');
    assignmentJoin($this->atelier, $this->kofi, DefaultAtelierRole::Designer);
    $this->pa = User::factory()->create(['first_name' => 'Efua']);
    assignmentJoin($this->atelier, $this->pa, DefaultAtelierRole::Pa);

    $this->client = User::factory()->client()->create();
    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->owner->id,
        'organization_id' => $this->atelier->id,
        'status' => 'confirmed',
    ]);
    $this->context = 'organization:'.$this->atelier->id;
});

it('assigns an order, notifies the member and lists it under their work', function (): void {
    $assignment = assignOrder($this->pa, $this->order->id, $this->ama->id, 'Cut and sew the skirt', $this->context)
        ->assertJsonMissingPath('errors')
        ->json('data.assignOrder');

    expect($assignment['assigneeId'])->toBe($this->ama->id)
        ->and($assignment['assigneeName'])->toBe('Ama')
        ->and($assignment['assignedByName'])->toBe('Efua')
        ->and($assignment['instructions'])->toBe('Cut and sew the skirt')
        ->and($assignment['releasedAt'])->toBeNull();

    $notification = $this->ama->notifications()->sole();
    expect($notification->type)->toBe(NotificationType::OrderAssigned)
        ->and($notification->body)->toContain('Cut and sew the skirt');

    expect(AuditLog::query()->where('action', 'atelier.order_assigned')->sole()->metadata)
        ->toMatchArray(['order_id' => $this->order->id, 'user_id' => $this->ama->id]);

    $work = assignmentGql($this->ama, MY_WORK, [], $this->context)->json('data.myWork');
    expect($work)->toHaveCount(1)
        ->and($work[0]['order']['id'])->toBe($this->order->id);
});

it('puts several members on one order, each with their own task', function (): void {
    assignOrder($this->owner, $this->order->id, $this->ama->id, 'Sewing', $this->context);
    assignOrder($this->owner, $this->order->id, $this->kofi->id, 'Beading', $this->context)
        ->assertJsonMissingPath('errors');

    expect(OrderAssignment::query()->open()->where('order_id', $this->order->id)->count())->toBe(2)
        ->and($this->ama->notifications()->count())->toBe(1)
        ->and($this->kofi->notifications()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'atelier.order_assigned')->count())->toBe(2);

    $query = 'query ($id: ID!) { order(id: $id) { assignments { assigneeName instructions releasedAt } } }';
    expect(assignmentGql($this->owner, $query, ['id' => $this->order->id], $this->context)->json('data.order.assignments'))
        ->toEqualCanonicalizing([
            ['assigneeName' => 'Ama', 'instructions' => 'Sewing', 'releasedAt' => null],
            ['assigneeName' => 'Kofi', 'instructions' => 'Beading', 'releasedAt' => null],
        ]);
    expect(assignmentGql($this->ama, MY_WORK, [], $this->context)->json('data.myWork.0.instructions'))->toBe('Sewing');
    expect(assignmentGql($this->kofi, MY_WORK, [], $this->context)->json('data.myWork.0.instructions'))->toBe('Beading');
});

it('shows an assignee only the fields their role allows', function (): void {
    assignOrder($this->owner, $this->order->id, $this->kofi->id, 'Beading', $this->context);

    $can = assignmentGql($this->kofi, 'query ($id: ID!) { order(id: $id) { viewerCan } }', ['id' => $this->order->id], $this->context)
        ->json('data.order.viewerCan');
    expect($can)->not->toContain('see_price');
});

it('refuses to assign the order again to the member who has it', function (): void {
    assignOrder($this->owner, $this->order->id, $this->ama->id, 'Cut and sew the skirt', $this->context);

    expect(assignOrder($this->owner, $this->order->id, $this->ama->id, 'Again', $this->context)->json('errors.0.message'))
        ->toBe('Ama already has this order');
});

it('releases one member and keeps the others on the order', function (): void {
    $amaRow = assignOrder($this->owner, $this->order->id, $this->ama->id, 'Sewing', $this->context)->json('data.assignOrder.id');
    assignOrder($this->owner, $this->order->id, $this->kofi->id, 'Beading', $this->context);

    assignmentGql($this->owner, RELEASE_ORDER, ['id' => $amaRow], $this->context)
        ->assertJsonPath('data.releaseOrderAssignment', true);

    expect(OrderAssignment::query()->findOrFail($amaRow)->released_at)->not->toBeNull()
        ->and(OrderAssignment::query()->open()->sole()->user_id)->toBe($this->kofi->id)
        ->and(AuditLog::query()->where('action', 'atelier.order_released')->sole()->metadata)
        ->toMatchArray(['order_id' => $this->order->id, 'user_id' => $this->ama->id])
        ->and(assignmentGql($this->ama, MY_WORK, [], $this->context)->json('data.myWork'))->toBe([]);

    expect(assignmentGql($this->owner, RELEASE_ORDER, ['id' => $amaRow], $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::NO_LONGER_ON);
});

it('refuses a release from someone outside the atelier', function (): void {
    $row = assignOrder($this->owner, $this->order->id, $this->ama->id, 'Sewing', $this->context)->json('data.assignOrder.id');
    $stranger = assignmentDesigner('Yaw');

    expect(assignmentGql($stranger, RELEASE_ORDER, ['id' => $row], 'designer')->json('errors.0.message'))
        ->toBe(ResolveActiveContext::NO_ACCESS);
    expect(OrderAssignment::query()->findOrFail($row)->released_at)->toBeNull();
});

it('refuses a member whose role cannot assign work', function (): void {
    $row = assignOrder($this->owner, $this->order->id, $this->kofi->id, 'Beading', $this->context)->json('data.assignOrder.id');

    expect(assignOrder($this->ama, $this->order->id, $this->kofi->id, 'Sew it', $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::NO_PERMISSION);
    expect(assignmentGql($this->ama, RELEASE_ORDER, ['id' => $row], $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::NO_PERMISSION);
});

it('refuses someone outside the atelier', function (): void {
    $stranger = assignmentDesigner('Yaw');

    expect(assignOrder($stranger, $this->order->id, $this->ama->id, 'Sew it', 'designer')->json('errors.0.message'))
        ->toBe(ResolveActiveContext::NO_ACCESS);
});

it('refuses while team production is off for the atelier', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, false);

    expect(assignOrder($this->owner, $this->order->id, $this->ama->id, 'Sew it', $this->context)->json('errors.0.message'))
        ->toBe(FeatureDirective::UNAVAILABLE);
});

it('refuses a member on a personal order, someone else\'s personal order and a closed order', function (): void {
    $personal = Order::factory()->create(['designer_id' => $this->owner->id, 'status' => 'confirmed']);
    expect(assignOrder($this->owner, $personal->id, $this->ama->id, 'Sew it', $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::NOT_MEMBER);
    expect(assignOrder($this->ama, $personal->id, $this->kofi->id, 'Sew it', $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::NOT_FOUND);

    $this->order->update(['status' => 'delivered']);
    expect(assignOrder($this->owner, $this->order->id, $this->ama->id, 'Sew it', $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::CLOSED);
});

it('refuses an assignee outside the atelier', function (): void {
    $outsider = assignmentDesigner('Yaw');

    expect(assignOrder($this->owner, $this->order->id, $outsider->id, 'Sew it', $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::NOT_MEMBER);
});

it('refuses an assignee with no designer profile, even when their role assigns work', function (): void {
    $response = assignOrder($this->owner, $this->order->id, $this->pa->id, 'Sew it', $this->context);

    expect($response->json('errors.0.message'))->toBe('Efua needs a designer profile to take production work')
        ->and($response->json('errors.0.extensions.code'))->toBe(OrderAssignmentService::NEEDS_DESIGNER_PROFILE)
        ->and(OrderAssignment::query()->exists())->toBeFalse();
});

it('shows the team to members and hides it from the client', function (): void {
    assignOrder($this->owner, $this->order->id, $this->ama->id, 'Cut and sew the skirt', $this->context);
    $query = 'query ($id: ID!) { order(id: $id) { assignments { assigneeName instructions } } }';

    expect(assignmentGql($this->owner, $query, ['id' => $this->order->id], $this->context)->json('data.order.assignments'))
        ->toBe([['assigneeName' => 'Ama', 'instructions' => 'Cut and sew the skirt']]);
    expect(assignmentGql($this->client, $query, ['id' => $this->order->id], 'client')->json('data.order.assignments'))
        ->toBeNull();
});

it('lets an assignee open the order even when their role cannot see orders', function (): void {
    $role = AtelierRole::create(['organization_id' => $this->atelier->id, 'name' => 'Beader', 'permissions' => ['see_comments']]);
    $beader = assignmentDesigner('Esi');
    OrganizationMember::create([
        'organization_id' => $this->atelier->id,
        'user_id' => $beader->id,
        'atelier_role_id' => $role->id,
        'joined_at' => now(),
    ]);
    $query = 'query ($id: ID!) { order(id: $id) { id } }';

    expect(assignmentGql($beader, $query, ['id' => $this->order->id], $this->context)->json('errors.0.message'))->not->toBeNull();

    assignOrder($this->owner, $this->order->id, $beader->id, 'Bead the bodice', $this->context);

    assignmentGql($beader, $query, ['id' => $this->order->id], $this->context)
        ->assertJsonPath('data.order.id', $this->order->id);
});

function assignmentDesigner(string $name): User
{
    $user = User::factory()->designer()->create(['first_name' => $name]);
    DesignerProfile::factory()->create(['user_id' => $user->id, 'display_name' => $name]);

    return $user->refresh();
}

function assignmentJoin(Organization $atelier, User $user, DefaultAtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $atelier->defaultRole($role)->id,
        'joined_at' => now(),
    ]);
}

function assignOrder(User $user, string $orderId, string $userId, string $instructions, string $context): TestResponse
{
    return assignmentGql($user, ASSIGN_ORDER, ['orderId' => $orderId, 'userId' => $userId, 'instructions' => $instructions], $context);
}

/**
 * @param  array<string, mixed>  $variables
 */
function assignmentGql(User $user, string $query, array $variables, string $context): TestResponse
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
