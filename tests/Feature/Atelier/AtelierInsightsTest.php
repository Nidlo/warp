<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\OrderStatus;
use App\Enums\OrderUpdateKind;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\OrderUpdate;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierInsightsService;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const INSIGHTS_QUERY = 'query ($atelierId: ID!, $from: Date!, $to: Date!) { atelierInsights(atelierId: $atelierId, from: $from, to: $to) { userId name started openNow finished avgStepHours onTimeRate changesRequested } }';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-06-30 12:00:00'));
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);

    $this->owner = insightsDesigner('Kente');
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->kofi = insightsDesigner('Kofi');
    insightsJoin($this->atelier, $this->kofi, DefaultAtelierRole::Designer);
});

it('counts work started in the range and work open now, on this atelier only', function (): void {
    insightsWork(insightsOrder($this), $this->kofi, '2026-06-10');
    insightsWork(insightsOrder($this), $this->kofi, '2026-05-01');
    insightsWork(insightsOrder($this), $this->kofi, '2026-06-12', '2026-06-13');
    insightsWork(insightsOrder($this, ['status' => 'cancelled']), $this->kofi, '2026-06-14');
    insightsWork(insightsOrder($this, ['organization_id' => null]), $this->kofi, '2026-06-15');

    expect(insightsFor($this, $this->kofi))->toMatchArray(['started' => 3, 'openNow' => 2, 'finished' => 1]);
});

it('averages the time from start to end of the work finished in the range', function (): void {
    insightsWork(insightsOrder($this), $this->kofi, '2026-06-10 08:00', '2026-06-10 14:00');
    insightsWork(insightsOrder($this), $this->kofi, '2026-06-11 08:00', '2026-06-12 08:00');
    insightsWork(insightsOrder($this), $this->kofi, '2026-04-01 08:00', '2026-05-01 08:00');

    expect((float) insightsFor($this, $this->kofi)['avgStepHours'])->toBe(15.0);
});

it('ends the last stage when the order is ready, since nobody releases it', function (): void {
    $order = insightsOrder($this, ['status' => 'delivered', 'ready_at' => '2026-06-11 08:00', 'delivered_at' => '2026-06-20 08:00']);
    insightsWork($order, $this->kofi, '2026-06-10 08:00');

    expect(insightsFor($this, $this->kofi))->toMatchArray(['openNow' => 0, 'finished' => 1, 'avgStepHours' => 24.0]);
});

it('counts work finished any time on the deadline day as on time', function (string $ended, float $rate): void {
    insightsWork(insightsOrder($this, ['deadline' => '2026-06-15 00:00']), $this->kofi, '2026-06-10', $ended);

    expect((float) insightsFor($this, $this->kofi)['onTimeRate'])->toBe($rate);
})->with([
    'before' => ['2026-06-14 10:00', 1.0],
    'on the day' => ['2026-06-15 18:00', 1.0],
    'after' => ['2026-06-16 00:01', 0.0],
]);

it('counts the whole deadline day where the client is ahead of UTC', function (): void {
    $order = insightsOrder($this, ['deadline' => '2026-06-14 23:00']);
    insightsWork($order, $this->kofi, '2026-06-10', '2026-06-15 18:00');

    expect((float) insightsFor($this, $this->kofi)['onTimeRate'])->toBe(1.0);
});

it('credits a change request to whoever posted the check-in', function (): void {
    $order = insightsOrder($this);
    insightsUpdate($order, $this->owner, OrderUpdateKind::CheckIn, '2026-05-10');
    insightsUpdate($order, $this->kofi, OrderUpdateKind::ChangeRequest, '2026-05-11');
    insightsUpdate($order, $this->kofi, OrderUpdateKind::CheckIn, '2026-05-30');
    insightsUpdate($order, $this->owner, OrderUpdateKind::ChangeRequest, '2026-06-02');
    insightsUpdate($order, $this->kofi, OrderUpdateKind::CheckIn, '2026-06-03');
    insightsUpdate($order, $this->owner, OrderUpdateKind::Approval, '2026-06-04');

    expect(insightsFor($this, $this->kofi)['changesRequested'])->toBe(1)
        ->and(insightsFor($this, $this->owner)['changesRequested'])->toBe(0);
});

it('shows a member with no work as zeros without rates', function (): void {
    expect(insightsFor($this, $this->kofi))->toBe([
        'userId' => $this->kofi->id,
        'name' => 'Kofi',
        'started' => 0,
        'openNow' => 0,
        'finished' => 0,
        'avgStepHours' => null,
        'onTimeRate' => null,
        'changesRequested' => 0,
    ]);
});

it('opens to admins and finance, and refuses other members even once cached', function (): void {
    foreach ([DefaultAtelierRole::Admin, DefaultAtelierRole::Finance] as $role) {
        $member = insightsDesigner($role->label());
        insightsJoin($this->atelier, $member, $role);
        insightsGql($this, $member)->assertJsonMissingPath('errors');
    }

    insightsGql($this, $this->kofi)
        ->assertJsonPath('errors.0.message', AtelierInsightsService::NO_ACCESS)
        ->assertJsonPath('data', null);
});

it('refuses someone outside the atelier without confirming it exists', function (): void {
    insightsGql($this, insightsDesigner('Yaw'))
        ->assertJsonPath('errors.0.message', ResolveActiveContext::NO_ACCESS);
});

it('takes ranges of up to a year', function (string $from, string $to, bool $allowed): void {
    $response = insightsGql($this, $this->owner, $from, $to);

    $allowed
        ? $response->assertJsonMissingPath('errors')
        : $response->assertJsonPath('errors.0.message', AtelierInsightsService::BAD_RANGE);
})->with([
    'one day' => ['2026-06-30', '2026-06-30', true],
    'a year' => ['2025-06-30', '2026-06-30', true],
    'backwards' => ['2026-06-30', '2026-06-01', false],
    'too long' => ['2025-01-01', '2026-06-30', false],
]);

it('serves the same range from the cache for ten minutes', function (): void {
    expect(insightsFor($this, $this->kofi)['started'])->toBe(0);
    insightsWork(insightsOrder($this), $this->kofi, '2026-06-10');
    expect(insightsFor($this, $this->kofi)['started'])->toBe(0);

    $this->travel(11)->minutes();
    expect(insightsFor($this, $this->kofi)['started'])->toBe(1);
});

function insightsDesigner(string $name): User
{
    $user = User::factory()->designer()->create(['first_name' => $name]);
    DesignerProfile::factory()->create(['user_id' => $user->id, 'display_name' => $name]);

    return $user->refresh();
}

function insightsJoin(Organization $atelier, User $user, DefaultAtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $atelier->defaultRole($role)->id,
        'joined_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function insightsOrder(object $test, array $attributes = []): Order
{
    return Order::factory()->create([
        'designer_id' => $test->owner->id,
        'organization_id' => $test->atelier->id,
        'status' => OrderStatus::Sewing,
        'deadline' => '2026-07-30',
        ...$attributes,
    ]);
}

function insightsWork(Order $order, User $user, string $started, ?string $released = null): OrderAssignment
{
    $assignment = $order->assignments()->make(['user_id' => $user->id, 'instructions' => 'Work', 'released_at' => $released]);
    $assignment->created_at = Carbon::parse($started);
    $assignment->save();

    return $assignment;
}

function insightsUpdate(Order $order, User $by, OrderUpdateKind $kind, string $at): void
{
    $update = new OrderUpdate([
        'order_id' => $order->id,
        'from_status' => $order->status,
        'to_status' => $order->status,
        'updated_by' => $by->id,
        'kind' => $kind,
    ]);
    $update->created_at = Carbon::parse($at);
    $update->save();
}

function insightsGql(object $test, User $viewer, string $from = '2026-06-01', string $to = '2026-06-30'): TestResponse
{
    app('auth')->forgetGuards();

    return $test->actingAs($viewer, 'web')
        ->withHeaders(['Referer' => 'http://localhost:3000/', 'Origin' => 'http://localhost:3000'])
        ->postJson('/graphql', ['query' => INSIGHTS_QUERY, 'variables' => ['atelierId' => $test->atelier->id, 'from' => $from, 'to' => $to]]);
}

/** @return array<string, mixed> */
function insightsFor(object $test, User $member): array
{
    return collect(insightsGql($test, $test->owner)->assertJsonMissingPath('errors')->json('data.atelierInsights'))
        ->firstWhere('userId', $member->id);
}
