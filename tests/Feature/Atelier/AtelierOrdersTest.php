<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\GraphQL\Directives\FeatureDirective;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Review;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use App\Services\Profile\DesignerStatsService;
use App\Services\Review\ReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(\Database\Seeders\BlueprintOptionSeeder::class);
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);

    $this->owner = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $this->owner->id, 'is_accepting_orders' => true]);
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);

    $this->member = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $this->member->id]);
    OrganizationMember::create([
        'organization_id' => $this->atelier->id,
        'user_id' => $this->member->id,
        'atelier_role_id' => $this->atelier->defaultRole(DefaultAtelierRole::Designer)->id,
        'joined_at' => now(),
    ]);

    $this->client = User::factory()->client()->create();
});

function atelierOrderGql(User $user, string $query, array $variables = [], ?string $context = null): TestResponse
{
    $headers = ['Referer' => 'http://localhost:3000/', 'Origin' => 'http://localhost:3000'];
    if ($context !== null) {
        $headers[ResolveActiveContext::HEADER] = $context;
    }

    return test()->actingAs($user, 'web')
        ->withHeaders($headers)
        ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}

function atelierOrderInput(array $overrides = []): array
{
    return array_merge([
        'blueprint' => [
            'garment_type' => 'dress',
            'occasion' => 'wedding',
            'design_details' => ['neckline' => 'v_neck', 'sleeve_style' => 'long', 'length' => 'floor', 'fit' => 'fitted'],
            'fabric_type' => 'lace',
        ],
        'budgetMin' => 15000,
        'budgetMax' => 50000,
        'deadline' => now()->addDays(14)->toDateString(),
    ], $overrides);
}

function atelierOrderFor(Organization $atelier, User $client, string $status = 'pending'): Order
{
    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $atelier->owner_id,
        'organization_id' => $atelier->id,
        'status' => $status,
    ]);
}

const CREATE_ATELIER_ORDER = 'mutation ($input: CreateOrderInput!) { createOrder(input: $input) { id designerId } }';
const MY_ORDER_IDS = '{ myOrders { data { id } } }';
const ORDER_BY_ID = 'query ($id: ID!) { order(id: $id) { id } }';

it('places an order with an atelier, owned by the atelier with its owner as designer', function (): void {
    $id = atelierOrderGql($this->client, CREATE_ATELIER_ORDER, ['input' => atelierOrderInput(['atelierId' => $this->atelier->id])])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.createOrder.designerId', $this->owner->id)
        ->json('data.createOrder.id');

    expect(Order::query()->findOrFail($id)->organization_id)->toBe($this->atelier->id);
});

it('keeps an order placed with a designer personal', function (): void {
    $id = atelierOrderGql($this->client, CREATE_ATELIER_ORDER, ['input' => atelierOrderInput(['designerId' => $this->owner->id])])
        ->assertJsonMissingPath('errors')
        ->json('data.createOrder.id');

    expect(Order::query()->findOrFail($id)->organization_id)->toBeNull();
});

it('refuses an order from an atelier the client belongs to', function (string $who): void {
    $user = $this->{$who};
    $user->clientProfile()->create();

    atelierOrderGql($user, CREATE_ATELIER_ORDER, ['input' => atelierOrderInput(['atelierId' => $this->atelier->id])])
        ->assertJsonPath('errors.0.extensions.validation.designerId.0', Order::SELF_ORDER_MESSAGE);

    expect(Order::query()->count())->toBe(0);
})->with(['owner', 'member']);

it('refuses an unknown or closed atelier', function (string $id): void {
    $closed = app(AtelierService::class)->create($this->owner, ['name' => 'Batik Lane']);
    $closed->delete();
    $value = $id === 'closed' ? $closed->id : $id;

    atelierOrderGql($this->client, CREATE_ATELIER_ORDER, ['input' => atelierOrderInput(['atelierId' => $value])])
        ->assertJsonPath('errors.0.extensions.validation.atelierId.0', 'Atelier not found.');
})->with(['closed', 'not-a-uuid', '00000000-0000-4000-8000-000000000000']);

it('refuses an atelier order while ateliers are switched off', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, false);

    atelierOrderGql($this->client, CREATE_ATELIER_ORDER, ['input' => atelierOrderInput(['atelierId' => $this->atelier->id])])
        ->assertJsonPath('errors.0.message', FeatureDirective::UNAVAILABLE);

    expect(Order::query()->count())->toBe(0);
});

it('asks for a designer when neither a designer nor an atelier is given', function (): void {
    atelierOrderGql($this->client, CREATE_ATELIER_ORDER, ['input' => atelierOrderInput()])
        ->assertJsonPath('errors.0.extensions.validation.designerId.0', 'Designer not found.');
});

it('keeps atelier orders out of the owner personal order list', function (): void {
    $atelierOrder = atelierOrderFor($this->atelier, $this->client);
    $personal = Order::factory()->create(['client_id' => $this->client->id, 'designer_id' => $this->owner->id]);

    $ids = atelierOrderGql($this->owner, MY_ORDER_IDS)->assertJsonMissingPath('errors')->json('data.myOrders.data.*.id');

    expect($ids)->toBe([$personal->id])->not->toContain($atelierOrder->id);
});

it('shows the client their atelier orders in their own list', function (): void {
    $atelierOrder = atelierOrderFor($this->atelier, $this->client);

    expect(atelierOrderGql($this->client, MY_ORDER_IDS)->json('data.myOrders.data.*.id'))->toBe([$atelierOrder->id]);
});

it('lists only the atelier orders inside the atelier context', function (string $who): void {
    $atelierOrder = atelierOrderFor($this->atelier, $this->client);
    Order::factory()->create(['client_id' => $this->client->id, 'designer_id' => $this->owner->id]);

    $ids = atelierOrderGql($this->{$who}, MY_ORDER_IDS, [], 'organization:'.$this->atelier->id)
        ->assertJsonMissingPath('errors')
        ->json('data.myOrders.data.*.id');

    expect($ids)->toBe([$atelierOrder->id]);
})->with(['owner', 'member']);

it('opens an atelier order for its members and its client', function (string $who): void {
    $order = atelierOrderFor($this->atelier, $this->client);

    atelierOrderGql($this->{$who}, ORDER_BY_ID, ['id' => $order->id])->assertJsonPath('data.order.id', $order->id);
})->with(['member', 'client']);

it('refuses an atelier order to someone outside the atelier', function (): void {
    $order = atelierOrderFor($this->atelier, $this->client);

    atelierOrderGql(User::factory()->designer()->create(), ORDER_BY_ID, ['id' => $order->id])
        ->assertJsonPath('errors.0.extensions.validation.authorization.0', 'You do not have access to this order.');
});

it('keeps atelier orders and their reviews off the owner public profile', function (): void {
    $atelierOrder = atelierOrderFor($this->atelier, $this->client, 'delivered');
    $personalOrder = Order::factory()->create(['client_id' => $this->client->id, 'designer_id' => $this->owner->id, 'status' => 'delivered']);
    Review::factory()->create(['order_id' => $atelierOrder->id, 'reviewer_id' => $this->client->id, 'designer_id' => $this->owner->id, 'rating' => 1]);
    $personalReview = Review::factory()->create(['order_id' => $personalOrder->id, 'reviewer_id' => $this->client->id, 'designer_id' => $this->owner->id, 'rating' => 5]);
    app(ReviewService::class)->recalculateDesignerRating($this->owner->id);

    $stats = app(DesignerStatsService::class)->forUser($this->owner->id);
    expect($stats->ordersCompleted)->toBe(1)
        ->and($stats->totalReviews)->toBe(1)
        ->and($stats->ratingAvg)->toBe(5.0)
        ->and((float) DesignerProfile::query()->where('user_id', $this->owner->id)->value('rating_avg'))->toBe(5.0)
        ->and(app(ReviewService::class)->getRatingBreakdown($this->owner->id)[1] ?? 0)->toBe(0);

    $reviewIds = atelierOrderGql($this->client, 'query ($id: ID!) { designerReviews(designerId: $id) { data { id } } }', ['id' => $this->owner->id])
        ->assertJsonMissingPath('errors')
        ->json('data.designerReviews.data.*.id');
    expect($reviewIds)->toBe([$personalReview->id]);
});
