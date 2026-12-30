<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\OrderActivityKind;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderActivity;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use App\Services\Order\OrderActivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const ACTIVITY_FEED = 'query ($id: ID!) { order(id: $id) { activity { kind actorName subject before after note hidden } } }';
const ACTIVITY_EDIT = 'mutation ($input: UpdateOrderInput!) { updateOrder(input: $input) { id } }';
const ACTIVITY_CALL = 'mutation ($orderId: ID!, $note: String!) { logOrderCall(orderId: $orderId, note: $note) { kind actorName note } }';

beforeEach(function (): void {
    $this->seed(\Database\Seeders\BlueprintOptionSeeder::class);
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, true);
    app(FeatureSwitches::class)->update(FeatureKey::AtelierRoles, true);

    $this->owner = orderActivityDesigner('Kente');
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->kofi = orderActivityDesigner('Kofi');
    orderActivityJoin($this->atelier, $this->kofi, $this->atelier->defaultRole(DefaultAtelierRole::Designer)->id);

    $this->client = User::factory()->client()->create();
    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->owner->id,
        'organization_id' => $this->atelier->id,
        'status' => 'sewing',
        'confirmed_price' => 30000,
        'blueprint' => ['garment_type' => 'Kaba'],
    ]);
    $this->context = 'organization:'.$this->atelier->id;
});

it('writes one entry per changed field, with before and after', function (): void {
    orderActivityGql($this->owner, ACTIVITY_EDIT, ['input' => [
        'orderId' => $this->order->id,
        'garmentType' => 'Gown',
        'confirmedPrice' => 35000,
        'budgetMin' => 20000,
        'budgetMax' => 40000,
        'deadline' => '2027-02-01',
        'clientPhone' => '0241234567',
    ]], $this->context)->assertJsonMissingPath('errors');

    $rows = OrderActivity::query()->get();
    expect($rows)->toHaveCount(5);
    $garment = $rows->firstWhere('kind', OrderActivityKind::BlueprintEdited);
    expect($garment->subject)->toBe('Garment type')
        ->and($garment->before)->toBe('Kaba')
        ->and($garment->after)->toBe('Gown')
        ->and($garment->actor_id)->toBe($this->owner->id);
    $price = $rows->firstWhere('kind', OrderActivityKind::PriceChanged);
    expect($price->before)->toBe(30000)->and($price->after)->toBe(35000);
    expect($rows->pluck('kind')->map->value->all())->toEqualCanonicalizing([
        'blueprint_edited', 'price_changed', 'budget_changed', 'deadline_changed', 'client_changed',
    ]);
});

it('writes nothing for an edit that changes no value', function (): void {
    orderActivityGql($this->owner, ACTIVITY_EDIT, ['input' => ['orderId' => $this->order->id, 'garmentType' => 'Kaba']], $this->context)
        ->assertJsonMissingPath('errors');

    expect(OrderActivity::query()->count())->toBe(0);
});

it('records the price agreed from a proposal', function (): void {
    $this->order->update(['counter_price' => 42000, 'counter_price_by' => $this->client->id, 'counter_price_at' => now()]);

    orderActivityGql($this->owner, 'mutation ($id: ID!) { acceptProposedPrice(orderId: $id) { id } }', ['id' => $this->order->id], $this->context)
        ->assertJsonMissingPath('errors');

    $row = OrderActivity::query()->sole();
    expect($row->kind)->toBe(OrderActivityKind::PriceChanged)
        ->and($row->before)->toBe(30000)
        ->and($row->after)->toBe(42000);
});

it('records cost-book adds, removals and purchases', function (): void {
    orderActivityGql($this->owner, 'mutation ($input: AddItemInput!) { addItem(input: $input) { id } }', ['input' => [
        'orderId' => $this->order->id, 'name' => 'Lace', 'unitCost' => 6000, 'quantity' => 2,
    ]], $this->context)->assertJsonMissingPath('errors');
    $item = OrderItem::query()->sole();
    orderActivityGql($this->owner, 'mutation ($id: ID) { togglePurchased(itemId: $id) { id } }', ['id' => $item->id], $this->context)
        ->assertJsonMissingPath('errors');
    orderActivityGql($this->owner, 'mutation ($id: ID!) { removeItem(itemId: $id) }', ['id' => $item->id], $this->context)
        ->assertJsonMissingPath('errors');

    $rows = OrderActivity::query()->get()->keyBy(fn (OrderActivity $a): string => $a->kind->value);
    expect($rows)->toHaveCount(3)
        ->and($rows['item_added']->subject)->toBe('Lace')
        ->and($rows['item_added']->after)->toBe(12000)
        ->and($rows['item_purchased']->after)->toBeTrue()
        ->and($rows['item_removed']->after)->toBe(12000);
});

it('logs a call at the top of the timeline and refuses outsiders and blank notes', function (): void {
    orderActivityGql($this->owner, ACTIVITY_EDIT, ['input' => ['orderId' => $this->order->id, 'garmentType' => 'Gown']], $this->context);

    orderActivityGql($this->kofi, ACTIVITY_CALL, ['orderId' => $this->order->id, 'note' => 'Client wants a longer hem'], $this->context)
        ->assertJsonPath('data.logOrderCall.kind', 'call_logged')
        ->assertJsonPath('data.logOrderCall.actorName', 'Kofi');

    $feed = orderActivityGql($this->owner, ACTIVITY_FEED, ['id' => $this->order->id], $this->context)->json('data.order.activity');
    expect($feed[0])->toMatchArray(['kind' => 'call_logged', 'note' => 'Client wants a longer hem']);

    $stranger = orderActivityDesigner('Esi');
    expect(orderActivityGql($stranger, ACTIVITY_CALL, ['orderId' => $this->order->id, 'note' => 'Hi'], 'designer')->json('errors.0.message'))
        ->toBe(OrderActivityService::NOT_ON_ORDER);
    expect(orderActivityGql($this->kofi, ACTIVITY_CALL, ['orderId' => $this->order->id, 'note' => '  '], $this->context)->json('errors'))
        ->not->toBeNull();
    expect(OrderActivity::query()->where('kind', 'call_logged')->count())->toBe(1);
});

it('merges stage moves, assignments, hand-offs and check-ins into one feed', function (): void {
    $this->order->updates()->create(['from_status' => 'cutting', 'to_status' => 'sewing', 'updated_by' => $this->owner->id]);
    $this->order->updates()->create(['from_status' => 'sewing', 'to_status' => 'sewing', 'notes' => 'Price proposed', 'updated_by' => $this->owner->id]);
    $this->order->updates()->create(['from_status' => 'sewing', 'to_status' => 'sewing', 'updated_by' => $this->kofi->id, 'kind' => 'check_in', 'notes' => 'Sewn']);
    $ama = orderActivityDesigner('Ama');
    orderActivityJoin($this->atelier, $ama, $this->atelier->defaultRole(DefaultAtelierRole::Designer)->id);
    $first = $this->order->assignments()->create(['user_id' => $this->kofi->id, 'assigned_by' => $this->owner->id, 'instructions' => 'Sew', 'stage' => 'sewing', 'released_at' => now()]);
    $this->order->assignments()->create(['user_id' => $ama->id, 'assigned_by' => $this->kofi->id, 'instructions' => 'Finish', 'stage' => 'finishing', 'handed_from_id' => $first->id]);

    $feed = collect(orderActivityGql($this->owner, ACTIVITY_FEED, ['id' => $this->order->id], $this->context)->json('data.order.activity'));

    expect($feed->pluck('kind')->all())->toEqualCanonicalizing(['stage_moved', 'check_in', 'assigned', 'handed_off']);
    expect($feed->firstWhere('kind', 'stage_moved'))->toMatchArray(['before' => 'Cutting', 'after' => 'Sewing']);
    expect($feed->firstWhere('kind', 'handed_off'))->toMatchArray([
        'actorName' => 'Kofi', 'subject' => 'Ama', 'before' => 'Sewing', 'after' => 'Finishing',
    ]);
});

it('leaves out amounts, item names and notes the viewer may not see', function (): void {
    $helper = User::factory()->create(['first_name' => 'Efua']);
    $role = $this->atelier->roles()->create(['name' => 'Helper', 'permissions' => ['view_orders']]);
    orderActivityJoin($this->atelier, $helper, $role->id);

    orderActivityGql($this->owner, ACTIVITY_EDIT, ['input' => ['orderId' => $this->order->id, 'confirmedPrice' => 35000]], $this->context);
    OrderItem::factory()->create(['order_id' => $this->order->id]);
    orderActivityGql($this->owner, 'mutation ($input: AddItemInput!) { addItem(input: $input) { id } }', ['input' => [
        'orderId' => $this->order->id, 'name' => 'Lace', 'unitCost' => 6000,
    ]], $this->context);
    orderActivityGql($this->owner, ACTIVITY_CALL, ['orderId' => $this->order->id, 'note' => 'Client wants a longer hem'], $this->context);

    $feed = collect(orderActivityGql($helper, ACTIVITY_FEED, ['id' => $this->order->id], $this->context)->json('data.order.activity'));

    expect($feed->firstWhere('kind', 'price_changed'))->toMatchArray(['before' => null, 'after' => null, 'hidden' => true]);
    expect($feed->firstWhere('kind', 'item_added'))->toMatchArray(['subject' => null, 'after' => null, 'hidden' => true]);
    expect($feed->firstWhere('kind', 'call_logged')['note'])->toBeNull();

    $ownerFeed = collect(orderActivityGql($this->owner, ACTIVITY_FEED, ['id' => $this->order->id], $this->context)->json('data.order.activity'));
    expect($ownerFeed->firstWhere('kind', 'price_changed'))->toMatchArray(['before' => '30000', 'after' => '35000', 'hidden' => false]);
});

it('keeps the timeline from the client', function (): void {
    orderActivityGql($this->owner, ACTIVITY_EDIT, ['input' => ['orderId' => $this->order->id, 'garmentType' => 'Gown']], $this->context);

    expect(orderActivityGql($this->client, ACTIVITY_FEED, ['id' => $this->order->id], 'client')->json('data.order.activity'))->toBeNull();
});

function orderActivityDesigner(string $name): User
{
    $user = User::factory()->designer()->create(['first_name' => $name]);
    DesignerProfile::factory()->create(['user_id' => $user->id, 'display_name' => $name]);

    return $user->refresh();
}

function orderActivityJoin(Organization $atelier, User $user, string $roleId): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $roleId,
        'joined_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $variables
 */
function orderActivityGql(User $user, string $query, array $variables, string $context): TestResponse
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
