<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\NotificationCategory;
use App\Enums\NotificationType;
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
use App\Services\Notification\NotificationMatrix;
use App\Services\Notification\NotificationService;
use App\Services\Notification\ResendMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const TEAM_NOTE_POST = 'mutation ($orderId: ID!, $note: String!) { postCheckIn(orderId: $orderId, note: $note) { id } }';
const TEAM_NOTE_APPROVE = 'mutation ($orderId: ID!) { approveCheckIn(orderId: $orderId) { id } }';
const TEAM_NOTE_CHANGES = 'mutation ($orderId: ID!, $note: String!) { requestCheckInChanges(orderId: $orderId, note: $note) { id } }';
const TEAM_NOTE_HAND_OFF = 'mutation ($id: ID!, $toUserId: ID!, $note: String!) { handOffOrderAssignment(id: $id, toUserId: $toUserId, note: $note) { id } }';

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, true);

    $this->owner = teamNoteDesigner('Kente');
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->admin = teamNoteDesigner('Esi');
    teamNoteJoin($this->atelier, $this->admin, DefaultAtelierRole::Admin);
    $this->pa = teamNoteDesigner('Yaw');
    teamNoteJoin($this->atelier, $this->pa, DefaultAtelierRole::Pa);
    $this->kofi = teamNoteDesigner('Kofi');
    teamNoteJoin($this->atelier, $this->kofi, DefaultAtelierRole::Designer);
    $this->ama = teamNoteDesigner('Ama');
    teamNoteJoin($this->atelier, $this->ama, DefaultAtelierRole::Designer);

    $this->client = User::factory()->client()->create();
    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->owner->id,
        'organization_id' => $this->atelier->id,
        'status' => 'finishing',
        'deadline' => now()->addWeek(),
    ]);
    $this->bead = $this->order->steps()->create(['name' => 'Bead', 'position' => 1, 'maps_to' => 'finishing']);
    $this->press = $this->order->steps()->create(['name' => 'Press', 'position' => 2, 'maps_to' => 'finishing']);
    $this->order->update(['current_step_id' => $this->bead->id]);
    $this->kofiRow = teamNoteAssign($this->order, $this->kofi, $this->owner, $this->bead);
    $this->context = 'organization:'.$this->atelier->id;
});

it('tells every assign-work holder about a check-in and nobody else', function (): void {
    teamNoteGql($this->kofi, TEAM_NOTE_POST, ['orderId' => $this->order->id, 'note' => 'Beading done'], $this->context)
        ->assertJsonMissingPath('errors');

    foreach ([$this->owner, $this->admin, $this->pa] as $reviewer) {
        $notification = $reviewer->notifications()->sole();
        expect($notification->type)->toBe(NotificationType::OrderCheckIn)
            ->and($notification->type->category())->toBe(NotificationCategory::Team)
            ->and($notification->title)->toBe('Check-in from Kofi');
    }
    expect($this->kofi->notifications()->count())->toBe(0)
        ->and($this->ama->notifications()->count())->toBe(0)
        ->and($this->client->notifications()->count())->toBe(0);
});

it('tells the poster when their check-in is approved or sent back', function (): void {
    teamNoteGql($this->kofi, TEAM_NOTE_POST, ['orderId' => $this->order->id, 'note' => 'Beading done'], $this->context);
    teamNoteGql($this->admin, TEAM_NOTE_CHANGES, ['orderId' => $this->order->id, 'note' => 'Tighter rows'], $this->context)
        ->assertJsonMissingPath('errors');

    $sentBack = $this->kofi->notifications()->sole();
    expect($sentBack->type)->toBe(NotificationType::ChangesRequested)
        ->and($sentBack->body)->toBe('Esi: Tighter rows');

    teamNoteGql($this->kofi, TEAM_NOTE_POST, ['orderId' => $this->order->id, 'note' => 'Fixed'], $this->context);
    teamNoteGql($this->admin, TEAM_NOTE_APPROVE, ['orderId' => $this->order->id], $this->context)
        ->assertJsonMissingPath('errors');

    expect($this->kofi->notifications()->pluck('type')->all())->toEqualCanonicalizing([NotificationType::ChangesRequested, NotificationType::CheckInApproved])
        ->and($this->client->notifications()->count())->toBe(0);
});

it('tells the admins a stage finished and the receiver it is theirs, once each', function (): void {
    teamNoteJoin($this->atelier, $receiver = teamNoteDesigner('Abena'), DefaultAtelierRole::Admin);

    teamNoteGql($this->kofi, TEAM_NOTE_HAND_OFF, ['id' => $this->kofiRow->id, 'toUserId' => $receiver->id, 'note' => 'Beads on'], $this->context)
        ->assertJsonMissingPath('errors');

    expect($receiver->notifications()->sole()->type)->toBe(NotificationType::OrderAssigned);
    foreach ([$this->owner, $this->admin, $this->pa] as $reviewer) {
        $notification = $reviewer->notifications()->sole();
        expect($notification->type)->toBe(NotificationType::StageFinished)
            ->and($notification->title)->toBe('Kofi finished Bead')
            ->and($notification->body)->toBe('Press is with Abena.');
    }
    expect($this->kofi->notifications()->count())->toBe(0)
        ->and($this->client->notifications()->count())->toBe(0);
});

it('tells the team once when an order in production passes its deadline', function (): void {
    $this->order->update(['deadline' => now()->subDays(2)]);

    $this->artisan('orders:notify-late')->assertSuccessful();
    $this->artisan('orders:notify-late')->assertSuccessful();

    foreach ([$this->owner, $this->admin, $this->pa, $this->kofi] as $person) {
        expect($person->notifications()->where('type', NotificationType::OrderLate)->count())->toBe(1);
    }
    expect($this->ama->notifications()->count())->toBe(0)
        ->and($this->client->notifications()->count())->toBe(0);
});

it('waits until the deadline day is over', function (): void {
    $this->order->update(['deadline' => today()]);

    $this->travelTo(today()->setTime(8, 0));
    $this->artisan('orders:notify-late')->assertSuccessful();
    expect($this->owner->notifications()->count())->toBe(0);

    $this->travelTo(today()->addDay()->setTime(8, 0));
    $this->artisan('orders:notify-late')->assertSuccessful();
    expect($this->owner->notifications()->sole()->type)->toBe(NotificationType::OrderLate);
});

it('skips orders not yet due, with no open work, or out of production', function (): void {
    $this->artisan('orders:notify-late')->assertSuccessful();

    Order::factory()->create([
        'designer_id' => $this->owner->id,
        'organization_id' => $this->atelier->id,
        'status' => 'finishing',
        'deadline' => now()->subDays(2),
    ]);
    $done = Order::factory()->create([
        'designer_id' => $this->owner->id,
        'organization_id' => $this->atelier->id,
        'status' => 'delivered',
        'deadline' => now()->subDays(2),
    ]);
    teamNoteAssign($done, $this->kofi, $this->owner, null);

    $this->artisan('orders:notify-late')->assertSuccessful();

    expect(User::query()->get()->sum(fn (User $user): int => $user->notifications()->where('type', NotificationType::OrderLate)->count()))->toBe(0);
});

it('honours the Team channel choices', function (): void {
    $this->admin->update([
        'email' => 'esi@example.com',
        'last_active_at' => now(),
        'notification_preferences' => [NotificationCategory::Team->value => ['email' => false, 'push' => false]],
    ]);
    $this->owner->update(['email' => 'kente@example.com', 'last_active_at' => now()]);

    $mailer = Mockery::mock(ResendMailer::class);
    $mailer->allows('isConfigured')->andReturn(true);
    $mailer->shouldReceive('send')->once()->withArgs(fn (string $to): bool => $to === 'kente@example.com')->andReturn(true);
    app()->instance(ResendMailer::class, $mailer);

    foreach ([$this->owner, $this->admin] as $user) {
        app(NotificationService::class)->send($user->refresh(), NotificationType::OrderCheckIn, 'Check-in from Kofi', 'Bead: done');
    }

    expect($this->admin->notifications()->count())->toBe(1);
});

it('shows the Team row to designers and hides it from clients', function (): void {
    $categories = fn (User $user): array => array_column(app(NotificationMatrix::class)->for($user)['rows'], 'category');

    expect($categories($this->kofi))->toContain('team')
        ->and($categories($this->client))->not->toContain('team');
});

function teamNoteDesigner(string $name): User
{
    $user = User::factory()->designer()->create(['first_name' => $name]);
    DesignerProfile::factory()->create(['user_id' => $user->id, 'display_name' => $name]);

    return $user->refresh();
}

function teamNoteJoin(Organization $atelier, User $user, DefaultAtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $atelier->defaultRole($role)->id,
        'joined_at' => now(),
    ]);
}

function teamNoteAssign(Order $order, User $assignee, User $by, ?OrderStep $step): OrderAssignment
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
function teamNoteGql(User $user, string $query, array $variables, string $context): TestResponse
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
