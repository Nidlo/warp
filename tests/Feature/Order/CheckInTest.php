<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Enums\OrderUpdateKind;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\OrderStep;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use App\Services\Media\ImageKitService;
use App\Services\Order\CheckInService;
use App\Services\Order\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const CHECK_IN_POST = 'mutation ($orderId: ID!, $note: String!) { postCheckIn(orderId: $orderId, note: $note) { id kind notes } }';
const CHECK_IN_APPROVE = 'mutation ($orderId: ID!) { approveCheckIn(orderId: $orderId) { id kind } }';
const CHECK_IN_CHANGES = 'mutation ($orderId: ID!, $note: String!) { requestCheckInChanges(orderId: $orderId, note: $note) { id kind notes } }';
const CHECK_IN_ORDER = 'query ($id: ID!) { order(id: $id) { viewerCanCheckIn pendingCheckIn { id notes } updates { kind } } }';
const CHECK_IN_ADVANCE = 'mutation ($input: UpdateOrderStatusInput!) { updateOrderStatus(input: $input) { id status } }';

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, true);

    $this->owner = checkInDesigner('Kente');
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->kofi = checkInDesigner('Kofi');
    checkInJoin($this->atelier, $this->kofi, DefaultAtelierRole::Designer);
    $this->ama = checkInDesigner('Ama');
    checkInJoin($this->atelier, $this->ama, DefaultAtelierRole::Designer);

    $this->client = User::factory()->client()->create();
    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->owner->id,
        'organization_id' => $this->atelier->id,
        'status' => 'finishing',
    ]);
    $this->bead = $this->order->steps()->create(['name' => 'Bead', 'position' => 1, 'maps_to' => 'finishing']);
    $this->press = $this->order->steps()->create(['name' => 'Press', 'position' => 2, 'maps_to' => 'finishing']);
    $this->order->update(['current_step_id' => $this->bead->id]);
    $this->kofiRow = checkInAssign($this->order, $this->kofi, $this->owner, $this->bead);
    $this->context = 'organization:'.$this->atelier->id;
});

it('posts a check-in on the current stage and tells the reviewers', function (): void {
    $row = checkInGql($this->kofi, CHECK_IN_POST, ['orderId' => $this->order->id, 'note' => 'Beading done'], $this->context)
        ->assertJsonMissingPath('errors')
        ->json('data.postCheckIn');

    expect($row['kind'])->toBe('check_in')->and($row['notes'])->toBe('Beading done');

    $notification = $this->owner->notifications()->sole();
    expect($notification->type)->toBe(NotificationType::OrderCheckIn)
        ->and($notification->title)->toBe('Check-in from Kofi')
        ->and($notification->body)->toBe('Bead: Beading done')
        ->and($this->kofi->notifications()->count())->toBe(0);

    $seen = checkInGql($this->owner, CHECK_IN_ORDER, ['id' => $this->order->id], $this->context)->json('data.order');
    expect($seen['pendingCheckIn']['notes'])->toBe('Beading done');
});

it('uploads check-in photos through ImageKit', function (): void {
    $imageKit = Mockery::mock(ImageKitService::class);
    $imageKit->shouldReceive('upload')->twice()->andReturn(['url' => 'https://ik.example/a.jpg'], ['url' => 'https://ik.example/b.jpg']);
    app()->instance(ImageKitService::class, $imageKit);

    $checkIn = app(CheckInService::class)->post($this->order, $this->kofi, 'Beading done', [
        UploadedFile::fake()->image('a.jpg'),
        UploadedFile::fake()->image('b.jpg'),
    ]);

    expect($checkIn->photos)->toBe(['https://ik.example/a.jpg', 'https://ik.example/b.jpg'])
        ->and($checkIn->step_id)->toBe($this->bead->id);
});

it('refuses a check-in from someone not on the order, and a second one while one waits', function (): void {
    expect(checkInGql($this->ama, CHECK_IN_POST, ['orderId' => $this->order->id, 'note' => 'Done'], $this->context)->json('errors.0.message'))
        ->toBe(CheckInService::NOT_ON_ORDER);
    expect(checkInGql($this->ama, CHECK_IN_ORDER, ['id' => $this->order->id], $this->context)->json('data.order.viewerCanCheckIn'))
        ->toBeFalse();

    checkInGql($this->kofi, CHECK_IN_POST, ['orderId' => $this->order->id, 'note' => 'Done'], $this->context);
    expect(checkInGql($this->kofi, CHECK_IN_POST, ['orderId' => $this->order->id, 'note' => 'Again'], $this->context)->json('errors.0.message'))
        ->toBe(CheckInService::ALREADY_PENDING);
});

it('holds the stage while a check-in waits, and lets it move on once approved', function (): void {
    checkInGql($this->kofi, CHECK_IN_POST, ['orderId' => $this->order->id, 'note' => 'Beading done'], $this->context);

    $blocked = checkInGql($this->owner, CHECK_IN_ADVANCE, ['input' => ['orderId' => $this->order->id, 'status' => 'finishing', 'stepId' => $this->press->id]], $this->context);
    expect($blocked->json('errors.0.message'))->toBe(OrderService::CHECK_IN_PENDING)
        ->and($blocked->json('errors.0.extensions.code'))->toBe('CHECK_IN_PENDING');

    $handOff = 'mutation ($id: ID!, $toUserId: ID!, $note: String!) { handOffOrderAssignment(id: $id, toUserId: $toUserId, note: $note) { id } }';
    expect(checkInGql($this->kofi, $handOff, ['id' => $this->kofiRow->id, 'toUserId' => $this->ama->id, 'note' => 'Press it'], $this->context)->json('errors.0.message'))
        ->toBe(OrderService::CHECK_IN_PENDING);
    expect($this->order->refresh()->current_step_id)->toBe($this->bead->id);

    checkInGql($this->owner, CHECK_IN_APPROVE, ['orderId' => $this->order->id], $this->context)
        ->assertJsonPath('data.approveCheckIn.kind', 'approval');
    expect($this->kofi->notifications()->sole()->title)->toBe('Check-in approved');

    checkInGql($this->kofi, $handOff, ['id' => $this->kofiRow->id, 'toUserId' => $this->ama->id, 'note' => 'Press it'], $this->context)
        ->assertJsonMissingPath('errors');
    expect($this->order->refresh()->current_step_id)->toBe($this->press->id);
});

it('sends a check-in back with a note and keeps the stage open', function (): void {
    checkInGql($this->kofi, CHECK_IN_POST, ['orderId' => $this->order->id, 'note' => 'Beading done'], $this->context);

    expect(checkInGql($this->owner, CHECK_IN_CHANGES, ['orderId' => $this->order->id, 'note' => '   '], $this->context)->json('errors'))
        ->not->toBeNull();

    checkInGql($this->owner, CHECK_IN_CHANGES, ['orderId' => $this->order->id, 'note' => 'Tighten the hem'], $this->context)
        ->assertJsonPath('data.requestCheckInChanges.kind', 'change_request');

    $notification = $this->kofi->notifications()->sole();
    expect($notification->title)->toBe('Changes requested')
        ->and($notification->body)->toBe('Kente: Tighten the hem')
        ->and($this->order->refresh()->current_step_id)->toBe($this->bead->id);

    $seen = checkInGql($this->kofi, CHECK_IN_ORDER, ['id' => $this->order->id], $this->context)->json('data.order');
    expect($seen['pendingCheckIn'])->toBeNull()
        ->and($seen['viewerCanCheckIn'])->toBeTrue()
        ->and(array_column($seen['updates'], 'kind'))->toEqualCanonicalizing(['check_in', 'change_request']);

    checkInGql($this->kofi, CHECK_IN_POST, ['orderId' => $this->order->id, 'note' => 'Hem tightened'], $this->context)
        ->assertJsonMissingPath('errors');
});

it('lets only those who assign work review a check-in', function (): void {
    checkInGql($this->kofi, CHECK_IN_POST, ['orderId' => $this->order->id, 'note' => 'Done'], $this->context);

    expect(checkInGql($this->ama, CHECK_IN_APPROVE, ['orderId' => $this->order->id], $this->context)->json('errors.0.message'))
        ->toBe(CheckInService::NO_REVIEW_RIGHTS);
    expect(checkInGql($this->kofi, CHECK_IN_APPROVE, ['orderId' => $this->order->id], $this->context)->json('errors.0.message'))
        ->toBe(CheckInService::NO_REVIEW_RIGHTS);
    expect(checkInGql($this->owner, CHECK_IN_APPROVE, ['orderId' => $this->order->id], $this->context)->json('errors'))->toBeNull();
    expect(checkInGql($this->owner, CHECK_IN_APPROVE, ['orderId' => $this->order->id], $this->context)->json('errors.0.message'))
        ->toBe(CheckInService::NOTHING_PENDING);
});

it('never shows check-ins to the client', function (): void {
    checkInGql($this->kofi, CHECK_IN_POST, ['orderId' => $this->order->id, 'note' => 'Beading done'], $this->context);
    checkInGql($this->owner, CHECK_IN_APPROVE, ['orderId' => $this->order->id], $this->context);

    $seen = checkInGql($this->client, CHECK_IN_ORDER, ['id' => $this->order->id], 'client')->json('data.order');
    expect($seen['pendingCheckIn'])->toBeNull()
        ->and(array_filter(array_column($seen['updates'], 'kind')))->toBe([]);

    $timeline = checkInGql($this->client, 'query ($orderId: ID!) { orderTimeline(orderId: $orderId) { kind } }', ['orderId' => $this->order->id], 'client')
        ->json('data.orderTimeline');
    expect(array_filter(array_column($timeline, 'kind')))->toBe([]);
});

it('takes a check-in from an outside collaborator on the order', function (): void {
    $esi = checkInDesigner('Esi');
    checkInAssign($this->order, $esi, $this->owner, null);

    checkInGql($esi, CHECK_IN_POST, ['orderId' => $this->order->id, 'note' => 'Embroidery done'], 'designer')
        ->assertJsonMissingPath('errors');
    expect($this->owner->notifications()->sole()->title)->toBe('Check-in from Esi');
});

it('checks in on Nidlo\'s stages', function (): void {
    $order = Order::factory()->create([
        'designer_id' => $this->owner->id,
        'organization_id' => $this->atelier->id,
        'status' => 'sewing',
    ]);
    checkInAssign($order, $this->kofi, $this->owner, null);

    checkInGql($this->kofi, CHECK_IN_POST, ['orderId' => $order->id, 'note' => 'Sewn'], $this->context);
    expect(app(OrderService::class)->pendingCheckIn($order)?->kind)->toBe(OrderUpdateKind::CheckIn);

    checkInGql($this->owner, CHECK_IN_APPROVE, ['orderId' => $order->id], $this->context);
    expect(app(OrderService::class)->pendingCheckIn($order))->toBeNull()
        ->and($order->refresh()->status)->toBe(OrderStatus::Sewing);
});

function checkInDesigner(string $name): User
{
    $user = User::factory()->designer()->create(['first_name' => $name]);
    DesignerProfile::factory()->create(['user_id' => $user->id, 'display_name' => $name]);

    return $user->refresh();
}

function checkInJoin(Organization $atelier, User $user, DefaultAtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $atelier->defaultRole($role)->id,
        'joined_at' => now(),
    ]);
}

function checkInAssign(Order $order, User $assignee, User $by, ?OrderStep $step): OrderAssignment
{
    return $order->assignments()->create([
        'user_id' => $assignee->id,
        'assigned_by' => $by->id,
        'instructions' => 'Work',
        'step_id' => $step?->id,
    ]);
}

/**
 * @param  array<string, mixed>  $variables
 */
function checkInGql(User $user, string $query, array $variables, string $context): TestResponse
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
