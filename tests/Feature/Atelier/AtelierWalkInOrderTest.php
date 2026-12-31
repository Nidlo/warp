<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\OrderStatus;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\Country;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\StageTemplate;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\Auth\AuthService;
use App\Services\FeatureSwitches;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const WALK_IN = 'mutation ($input: CreateInternalOrderInput!) { createInternalOrder(input: $input) { id status isInternal designerId } }';

beforeEach(function (): void {
    Cache::forget('active_countries');
    Country::create([
        'name' => 'Ghana',
        'iso2' => 'GH',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'is_active' => true,
        'phone_digits' => 10,
        'phone_starts_with_zero' => true,
    ]);
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, true);

    $this->sms = [];
    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')->andReturnUsing(function (string $phone, string $message): bool {
        $this->sms[] = $message;

        return true;
    });
    app()->instance(SmsService::class, $sms);

    $this->owner = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $this->owner->id, 'is_accepting_orders' => true]);
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->pa = User::factory()->create();
    walkInJoin($this->atelier, $this->pa, DefaultAtelierRole::Pa);
    $this->context = 'organization:'.$this->atelier->id;
});

it('lets the owner log a walk-in order in the atelier', function (): void {
    $order = walkIn($this->owner, walkInInput(), $this->context)->assertJsonMissingPath('errors')->json('data.createInternalOrder');

    $saved = Order::query()->findOrFail($order['id']);
    expect($saved->organization_id)->toBe($this->atelier->id)
        ->and($saved->designer_id)->toBe($this->owner->id)
        ->and($saved->is_internal)->toBeTrue()
        ->and($saved->status)->toBe(OrderStatus::Confirmed)
        ->and($saved->client_name)->toBe('Esi Walk-in');
});

it('lets a PA without a designer profile log one, recorded as theirs', function (): void {
    $id = walkIn($this->pa, walkInInput(), $this->context)->assertJsonMissingPath('errors')->json('data.createInternalOrder.id');

    $saved = Order::query()->findOrFail($id);
    expect($saved->designer_id)->toBe($this->owner->id)
        ->and($saved->updates()->first()->updated_by)->toBe($this->pa->id);
});

it('refuses a member whose role cannot create orders', function (): void {
    $designer = User::factory()->designer()->create();
    walkInJoin($this->atelier, $designer, DefaultAtelierRole::Designer);

    walkIn($designer, walkInInput(), $this->context)
        ->assertJsonPath('errors.0.message', "You don't have permission to create orders for this atelier");

    expect(Order::query()->count())->toBe(0);
});

it('is refused while team production is off', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, false);

    walkIn($this->owner, walkInInput(), $this->context)
        ->assertJsonPath('errors.0.message', "This feature isn't available yet");
});

it('takes only the contact inside an atelier, not an existing client or measurement', function (string $field, string $message): void {
    walkIn($this->owner, walkInInput([$field => (string) \Illuminate\Support\Str::uuid()]), $this->context)
        ->assertJsonPath("errors.0.extensions.validation.{$field}.0", $message);
})->with([
    ['clientId', "Enter the client's phone or email."],
    ['measurementId', "Add measurements from the order once it's created."],
]);

it('lists the order in the atelier and not in the owner personal orders', function (): void {
    $id = walkIn($this->owner, walkInInput(), $this->context)->json('data.createInternalOrder.id');
    $query = '{ myOrders { data { id } } }';

    $inAtelier = walkInGql($this->owner, $query, [], $this->context)->json('data.myOrders.data');
    expect(array_column($inAtelier, 'id'))->toBe([$id]);
});

it('keeps the order out of the owner personal orders', function (): void {
    walkIn($this->owner, walkInInput(), $this->context);

    $personal = walkInGql($this->owner, '{ myOrders { data { id } } }', [], 'designer')->json('data.myOrders.data');
    expect($personal)->toBe([]);
});

it('uses the atelier default stages', function (): void {
    $template = StageTemplate::create(['organization_id' => $this->atelier->id, 'name' => 'Atelier flow', 'is_default' => true]);
    $template->steps()->createMany(collect(['fabric_ready', 'cutting', 'sewing', 'finishing', 'ready'])
        ->map(fn (string $status, int $i): array => ['name' => "Stage {$i}", 'position' => $i + 1, 'maps_to' => $status])->all());

    $id = walkIn($this->owner, walkInInput(), $this->context)->json('data.createInternalOrder.id');

    expect(Order::query()->findOrFail($id)->steps()->count())->toBe(5);
});

it('texts the walk-in client naming the atelier', function (): void {
    walkIn($this->owner, walkInInput(), $this->context)->assertJsonMissingPath('errors');

    expect(collect($this->sms)->filter(fn (string $m): bool => str_contains($m, 'created by Kente House')))->toHaveCount(1);
});

it('shows the order in the client account once they verify that phone', function (): void {
    $id = walkIn($this->owner, walkInInput(), $this->context)->json('data.createInternalOrder.id');
    $client = User::factory()->client()->create(['phone' => '+233241234567', 'phone_verified_at' => now()]);

    app(AuthService::class)->linkOrdersByPhone($client);

    expect(Order::query()->findOrFail($id)->client_id)->toBe($client->id);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function walkInInput(array $overrides = []): array
{
    return array_merge([
        'garmentType' => 'kaba_and_slit',
        'clientName' => 'Esi Walk-in',
        'clientPhone' => '0241234567',
        'budgetMin' => 30000,
        'budgetMax' => 35000,
        'deadline' => now()->addDays(14)->toIso8601String(),
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $input
 */
function walkIn(User $user, array $input, string $context): TestResponse
{
    return walkInGql($user, WALK_IN, ['input' => $input], $context);
}

/**
 * @param  array<string, mixed>  $variables
 */
function walkInGql(User $user, string $query, array $variables, string $context): TestResponse
{
    return test()->actingAs($user, 'web')
        ->withHeaders([
            'Referer' => 'http://localhost:3000/',
            'Origin' => 'http://localhost:3000',
            ResolveActiveContext::HEADER => $context,
        ])
        ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}

function walkInJoin(Organization $atelier, User $user, DefaultAtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $atelier->defaultRole($role)->id,
        'joined_at' => now(),
    ]);
}
