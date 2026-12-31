<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\MemberAvailability;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrganizationMember;
use App\Models\Specialization;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const MEMBER_DETAILS_UPDATE = 'mutation ($atelierId: ID!, $userId: ID!, $skills: [String!]!, $availability: String!, $awayUntil: Date) { updateAtelierMember(atelierId: $atelierId, userId: $userId, skills: $skills, availability: $availability, awayUntil: $awayUntil) { userId skills availability awayUntil openWork } }';
const MEMBER_DETAILS_LIST = 'query ($atelierId: ID!) { atelierMembers(atelierId: $atelierId) { userId skills availability awayUntil openWork } }';

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);

    foreach (['kente', 'beading', 'embroidery', 'tailoring'] as $slug) {
        Specialization::query()->create(['name' => ucfirst($slug), 'slug' => $slug, 'is_pending' => false]);
    }
    Specialization::query()->create(['name' => 'Pending', 'slug' => 'pending-one', 'is_pending' => true]);

    $this->owner = memberDetailsDesigner('Kente', ['kente']);
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->admin = memberDetailsDesigner('Esi');
    memberDetailsJoin($this->atelier, $this->admin, DefaultAtelierRole::Admin);
    $this->kofi = memberDetailsDesigner('Kofi', ['tailoring']);
    memberDetailsJoin($this->atelier, $this->kofi, DefaultAtelierRole::Designer);
    $this->ama = memberDetailsDesigner('Ama');
    memberDetailsJoin($this->atelier, $this->ama, DefaultAtelierRole::Designer);
});

it('lets a member set their own skills and availability', function (): void {
    $row = memberDetailsGql($this->kofi, MEMBER_DETAILS_UPDATE, [
        'atelierId' => $this->atelier->id,
        'userId' => $this->kofi->id,
        'skills' => ['beading', 'embroidery', 'beading'],
        'availability' => 'away',
        'awayUntil' => today()->addDays(5)->toDateString(),
    ])->assertJsonMissingPath('errors')->json('data.updateAtelierMember');

    expect($row['skills'])->toBe(['beading', 'embroidery'])
        ->and($row['availability'])->toBe('away')
        ->and($row['awayUntil'])->toBe(today()->addDays(5)->toDateString());
});

it('lets a member who manages members change anyone', function (): void {
    memberDetailsGql($this->admin, MEMBER_DETAILS_UPDATE, [
        'atelierId' => $this->atelier->id,
        'userId' => $this->ama->id,
        'skills' => ['kente'],
        'availability' => 'busy',
    ])->assertJsonMissingPath('errors');

    $member = memberDetailsRow($this->atelier->id, $this->ama);
    expect($member->skills)->toBe(['kente'])->and($member->availability)->toBe(MemberAvailability::Busy);
});

it("refuses to change another member's details without the permission", function (): void {
    memberDetailsGql($this->kofi, MEMBER_DETAILS_UPDATE, [
        'atelierId' => $this->atelier->id,
        'userId' => $this->ama->id,
        'skills' => ['kente'],
        'availability' => 'busy',
    ])->assertJsonPath('errors.0.message', AtelierService::CANNOT_EDIT_MEMBER);

    expect(memberDetailsRow($this->atelier->id, $this->ama)->availability)->toBe(MemberAvailability::Available);
});

it('refuses someone outside the atelier', function (): void {
    $outsider = memberDetailsDesigner('Yaw');

    memberDetailsGql($outsider, MEMBER_DETAILS_UPDATE, [
        'atelierId' => $this->atelier->id,
        'userId' => $outsider->id,
        'skills' => [],
        'availability' => 'busy',
    ])->assertJsonPath('errors.0.message', fn (string $message): bool => $message !== '');

    expect(OrganizationMember::query()->where('user_id', $outsider->id)->exists())->toBeFalse();
});

it('refuses unknown, pending and too many skills', function (array $skills): void {
    memberDetailsGql($this->kofi, MEMBER_DETAILS_UPDATE, [
        'atelierId' => $this->atelier->id,
        'userId' => $this->kofi->id,
        'skills' => $skills,
        'availability' => 'available',
    ])->assertJsonPath('errors.0.message', AtelierService::UNKNOWN_SKILL);
})->with([
    'unknown' => [['made-up']],
    'pending' => [['pending-one']],
    'too many' => [array_map(fn (int $i): string => "skill-{$i}", range(1, 11))],
]);

it('needs a return date in the next year to be away, and clears it otherwise', function (): void {
    foreach ([null, today()->toDateString(), today()->addYears(2)->toDateString()] as $date) {
        memberDetailsGql($this->kofi, MEMBER_DETAILS_UPDATE, [
            'atelierId' => $this->atelier->id,
            'userId' => $this->kofi->id,
            'skills' => [],
            'availability' => 'away',
            'awayUntil' => $date,
        ])->assertJsonPath('errors.0.message', AtelierService::AWAY_DATE);
    }

    $row = memberDetailsGql($this->kofi, MEMBER_DETAILS_UPDATE, [
        'atelierId' => $this->atelier->id,
        'userId' => $this->kofi->id,
        'skills' => [],
        'availability' => 'busy',
        'awayUntil' => today()->addDays(3)->toDateString(),
    ])->json('data.updateAtelierMember');

    expect($row['availability'])->toBe('busy')
        ->and($row['awayUntil'])->toBeNull()
        ->and(memberDetailsRow($this->atelier->id, $this->kofi)->away_until)->toBeNull();
});

it('reads an away member as available once their date has passed', function (): void {
    memberDetailsRow($this->atelier->id, $this->ama)->update([
        'availability' => MemberAvailability::Away,
        'away_until' => today()->subDay(),
    ]);
    memberDetailsRow($this->atelier->id, $this->kofi)->update([
        'availability' => MemberAvailability::Away,
        'away_until' => today(),
    ]);

    $rows = collect(memberDetailsGql($this->owner, MEMBER_DETAILS_LIST, ['atelierId' => $this->atelier->id])->json('data.atelierMembers'))
        ->keyBy('userId');

    expect($rows[$this->ama->id]['availability'])->toBe('available')
        ->and($rows[$this->ama->id]['awayUntil'])->toBeNull()
        ->and($rows[$this->kofi->id]['availability'])->toBe('away');
});

it('falls back to profile specializations and counts open work on this atelier only', function (): void {
    $order = Order::factory()->create(['designer_id' => $this->owner->id, 'organization_id' => $this->atelier->id]);
    $order->assignments()->create(['user_id' => $this->kofi->id, 'assigned_by' => $this->owner->id, 'instructions' => 'Cut']);
    $done = Order::factory()->create(['designer_id' => $this->owner->id, 'organization_id' => $this->atelier->id]);
    $done->assignments()->create(['user_id' => $this->kofi->id, 'assigned_by' => $this->owner->id, 'instructions' => 'Sew', 'released_at' => now()]);
    $elsewhere = Order::factory()->create(['designer_id' => $this->kofi->id]);
    $elsewhere->assignments()->create(['user_id' => $this->kofi->id, 'assigned_by' => $this->kofi->id, 'instructions' => 'Own']);

    $rows = collect(memberDetailsGql($this->ama, MEMBER_DETAILS_LIST, ['atelierId' => $this->atelier->id])->json('data.atelierMembers'))
        ->keyBy('userId');

    expect($rows[$this->kofi->id]['skills'])->toBe(['tailoring'])
        ->and($rows[$this->kofi->id]['openWork'])->toBe(1)
        ->and($rows[$this->ama->id]['skills'])->toBe([])
        ->and($rows[$this->ama->id]['openWork'])->toBe(0);
});

it('leaves finished and closed orders out of the open work', function (array $order): void {
    Order::factory()->create(['designer_id' => $this->owner->id, 'organization_id' => $this->atelier->id, ...$order])
        ->assignments()->create(['user_id' => $this->kofi->id, 'assigned_by' => $this->owner->id, 'instructions' => 'Sew']);
    $this->travel(1)->days();

    $rows = collect(memberDetailsGql($this->owner, MEMBER_DETAILS_LIST, ['atelierId' => $this->atelier->id])->json('data.atelierMembers'))
        ->keyBy('userId');

    expect($rows[$this->kofi->id]['openWork'])->toBe(0);
})->with([
    'ready' => fn (): array => ['status' => 'ready', 'ready_at' => now()->addHour()],
    'delivered' => fn (): array => ['status' => 'delivered', 'delivered_at' => now()->addHour()],
    'cancelled' => [['status' => 'cancelled']],
    'declined' => [['status' => 'declined']],
]);

/**
 * @param  list<string>  $specializations
 */
function memberDetailsDesigner(string $name, array $specializations = []): User
{
    $user = User::factory()->designer()->create(['first_name' => $name]);
    DesignerProfile::factory()->create(['user_id' => $user->id, 'display_name' => $name, 'specializations' => $specializations]);

    return $user->refresh();
}

function memberDetailsJoin(App\Models\Organization $atelier, User $user, DefaultAtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $atelier->defaultRole($role)->id,
        'joined_at' => now(),
    ]);
}

function memberDetailsRow(string $atelierId, User $user): OrganizationMember
{
    return OrganizationMember::query()->where('organization_id', $atelierId)->where('user_id', $user->id)->sole();
}

/**
 * @param  array<string, mixed>  $variables
 */
function memberDetailsGql(User $user, string $query, array $variables): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'web')
        ->withHeaders(['Referer' => 'http://localhost:3000/', 'Origin' => 'http://localhost:3000'])
        ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}
