<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\AtelierRole;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderMemberPermission;
use App\Models\OrderUpdate;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use App\Services\Order\OrderOfferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::AtelierRoles, true);

    $this->owner = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $this->owner->id]);
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->client = User::factory()->client()->create();

    $this->member = User::factory()->create(['first_name' => 'Kojo']);
    visibilityJoin($this->atelier, $this->member, $this->atelier->defaultRole(DefaultAtelierRole::Designer));

    $this->order = visibleOrder($this->atelier, $this->client, ['notes' => 'Client wants extra lining']);
    OrderItem::factory()->create(['order_id' => $this->order->id, 'name' => 'Lace', 'unit_cost' => 4000, 'quantity' => 2]);
    OrderUpdate::factory()->create(['order_id' => $this->order->id, 'notes' => 'Fabric arrived late']);
});

const VISIBLE_ORDER = 'query ($id: ID!) { order(id: $id) {
    budgetMin budgetMax confirmedPrice paymentSummary { totalPaid } paymentSchedule { id } payments { id }
    items { name unitCost totalCost } materials { name } notes updates { notes } viewerCan
} }';

it('hides the price and cost book from a designer, keeping materials and comments', function (): void {
    $order = visibilityGql($this->member, VISIBLE_ORDER, ['id' => $this->order->id])
        ->assertJsonMissingPath('errors')->json('data.order');

    expect($order['budgetMin'])->toBeNull()
        ->and($order['budgetMax'])->toBeNull()
        ->and($order['confirmedPrice'])->toBeNull()
        ->and($order['paymentSummary'])->toBeNull()
        ->and($order['paymentSchedule'])->toBe([])
        ->and($order['payments'])->toBe([])
        ->and($order['items'])->toBe([['name' => 'Lace', 'unitCost' => null, 'totalCost' => null]])
        ->and($order['notes'])->toBe('Client wants extra lining')
        ->and($order['updates'][0]['notes'])->toBe('Fabric arrived late')
        ->and($order['viewerCan'])->toBe(['see_materials', 'see_comments']);
});

it('shows offers only to members who may see the price, and lets no member answer them', function (bool $seesPrice, ?int $price, array $offers): void {
    $this->order->update(['status' => 'pending']);
    $offer = $this->order->offers()->create(['author_id' => $this->client->id, 'amount' => 41000, 'state' => 'open']);
    $viewer = User::factory()->create();
    visibilityJoin($this->atelier, $viewer, visibilityRole($this->atelier, 'Helper', $seesPrice ? ['view_orders', 'see_price'] : ['view_orders']));

    visibilityGql($viewer, 'query ($id: ID!) { order(id: $id) { counterPrice offers { amount } } }', ['id' => $this->order->id])
        ->assertJsonPath('data.order', ['counterPrice' => $price, 'offers' => $offers]);
    visibilityGql($viewer, 'mutation ($id: ID!) { acceptOffer(offerId: $id) { id } }', ['id' => $offer->id])
        ->assertJsonPath('errors.0.message', OrderOfferService::NOT_YOURS);
    expect($offer->fresh()->state->value)->toBe('open');
})->with([
    'sees the price' => [true, 41000, [['amount' => 41000]]],
    'does not see the price' => [false, null, []],
]);

it('hides materials and comments when the role lacks them', function (): void {
    $finance = User::factory()->create();
    visibilityJoin($this->atelier, $finance, visibilityRole($this->atelier, 'Bookkeeper', ['view_orders', 'see_price', 'see_cost_book']));

    $order = visibilityGql($finance, VISIBLE_ORDER, ['id' => $this->order->id])
        ->assertJsonMissingPath('errors')->json('data.order');

    expect($order['budgetMax'])->toBe($this->order->budget_max)
        ->and($order['items'])->toBe([])
        ->and($order['materials'])->toBe([])
        ->and($order['notes'])->toBeNull()
        ->and($order['updates'][0]['notes'])->toBeNull();
});

it('shows a member the price on one order once the owner allows it there', function (): void {
    OrderMemberPermission::create(['order_id' => $this->order->id, 'user_id' => $this->member->id, 'permission' => 'see_price', 'allowed' => true]);

    expect(visibilityGql($this->member, VISIBLE_ORDER, ['id' => $this->order->id])->json('data.order.budgetMax'))
        ->toBe($this->order->budget_max);
});

it('keeps the price hidden on the orders the owner did not open up', function (): void {
    $other = visibleOrder($this->atelier, $this->client);
    OrderMemberPermission::create(['order_id' => $this->order->id, 'user_id' => $this->member->id, 'permission' => 'see_price', 'allowed' => true]);

    expect(visibilityGql($this->member, VISIBLE_ORDER, ['id' => $other->id])->json('data.order.budgetMax'))->toBeNull();
});

it('hides what the role allows when the owner turns it off on an order', function (): void {
    OrderMemberPermission::create(['order_id' => $this->order->id, 'user_id' => $this->member->id, 'permission' => 'see_comments', 'allowed' => false]);

    expect(visibilityGql($this->member, VISIBLE_ORDER, ['id' => $this->order->id])->json('data.order.notes'))->toBeNull();
});

it('shows the client everything', function (): void {
    $order = visibilityGql($this->client, VISIBLE_ORDER, ['id' => $this->order->id])->json('data.order');

    expect($order['budgetMax'])->toBe($this->order->budget_max)
        ->and($order['items'][0]['unitCost'])->toBe(4000)
        ->and($order['viewerCan'])->toHaveCount(4);
});

it('shows the owner everything', function (): void {
    $order = visibilityGql($this->owner, VISIBLE_ORDER, ['id' => $this->order->id])->json('data.order');

    expect($order['items'][0]['totalCost'])->toBe(8000)
        ->and($order['viewerCan'])->toHaveCount(4);
});

it('leaves orders outside an atelier as they were', function (): void {
    $designer = User::factory()->designer()->create();
    $personal = Order::factory()->create(['client_id' => $this->client->id, 'designer_id' => $designer->id]);

    $order = visibilityGql($designer, VISIBLE_ORDER, ['id' => $personal->id])->json('data.order');

    expect($order['budgetMax'])->toBe($personal->budget_max)
        ->and($order['viewerCan'])->toHaveCount(4);
});

it('refuses the order to a member whose role cannot see orders', function (): void {
    $helper = User::factory()->create();
    visibilityJoin($this->atelier, $helper, visibilityRole($this->atelier, 'Errands', ['see_comments']));

    visibilityGql($helper, VISIBLE_ORDER, ['id' => $this->order->id])
        ->assertJsonPath('errors.0.extensions.validation.authorization.0', 'You do not have access to this order.');
});

it('lists no atelier orders to a member whose role cannot see orders', function (): void {
    $helper = User::factory()->create();
    visibilityJoin($this->atelier, $helper, visibilityRole($this->atelier, 'Errands', ['see_comments']));

    visibilityGql($helper, '{ myOrders { data { id } } }', [], 'organization:'.$this->atelier->id)
        ->assertJsonPath('data.myOrders.data', []);
});

it('checks a list of orders in a fixed number of queries', function (): void {
    $query = '{ myOrders { data { budgetMax notes items { unitCost } updates { notes } } } }';
    $context = 'organization:'.$this->atelier->id;
    $count = function () use ($query, $context): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        visibilityGql($this->member, $query, [], $context)->assertJsonMissingPath('errors');

        return count(DB::getQueryLog());
    };

    $withOne = $count();
    foreach (range(1, 5) as $i) {
        $extra = visibleOrder($this->atelier, $this->client);
        OrderItem::factory()->create(['order_id' => $extra->id]);
    }

    expect($count())->toBeLessThanOrEqual($withOne + 1);
});

describe('who sees what on an order', function (): void {
    it('lists each member with their access to the owner', function (): void {
        OrderMemberPermission::create(['order_id' => $this->order->id, 'user_id' => $this->member->id, 'permission' => 'see_price', 'allowed' => true]);

        $access = visibilityGql($this->owner, 'query ($id: ID!) { order(id: $id) { memberAccess { userId name roleName permissions overrides { permission allowed } } } }', ['id' => $this->order->id])
            ->json('data.order.memberAccess');

        expect($access)->toBe([[
            'userId' => $this->member->id,
            'name' => 'Kojo',
            'roleName' => 'Designer',
            'permissions' => ['see_price', 'see_materials', 'see_comments'],
            'overrides' => [['permission' => 'see_price', 'allowed' => true]],
        ]]);
    });

    it('shows the access list to nobody who cannot manage roles', function (): void {
        expect(visibilityGql($this->member, 'query ($id: ID!) { order(id: $id) { memberAccess { userId } } }', ['id' => $this->order->id])
            ->json('data.order.memberAccess'))->toBe([]);
    });

    it('lets the owner allow and then clear one part for one member', function (): void {
        visibilityGql($this->owner, SET_ORDER_ACCESS, ['order' => $this->order->id, 'user' => $this->member->id, 'permission' => 'see_price', 'allowed' => true])
            ->assertJsonPath('data.setOrderMemberPermission', true);
        expect(OrderMemberPermission::query()->sole()->allowed)->toBeTrue();

        visibilityGql($this->owner, SET_ORDER_ACCESS, ['order' => $this->order->id, 'user' => $this->member->id, 'permission' => 'see_price', 'allowed' => null])
            ->assertJsonPath('data.setOrderMemberPermission', true);
        expect(OrderMemberPermission::query()->count())->toBe(0);

        $log = AuditLog::query()->where('action', 'atelier.order_permission_changed')->get();
        expect($log)->toHaveCount(2)
            ->and($log->last()->metadata)->toMatchArray(['before' => true, 'after' => null, 'permission' => 'see_price']);
    });

    it('refuses a member without the manage-roles permission', function (): void {
        visibilityGql($this->member, SET_ORDER_ACCESS, ['order' => $this->order->id, 'user' => $this->member->id, 'permission' => 'see_price', 'allowed' => true])
            ->assertJsonPath('errors.0.message', "You don't have permission to manage this atelier's roles");
    });

    it('never lets a manager open up what they cannot see', function (): void {
        $manager = User::factory()->create();
        visibilityJoin($this->atelier, $manager, visibilityRole($this->atelier, 'Manager', ['view_orders', 'manage_roles']));

        visibilityGql($manager, SET_ORDER_ACCESS, ['order' => $this->order->id, 'user' => $this->member->id, 'permission' => 'see_price', 'allowed' => true])
            ->assertJsonPath('errors.0.message', "You can't give a permission you don't have");
    });

    it('refuses other keys, the owner and people outside the atelier', function (): void {
        visibilityGql($this->owner, SET_ORDER_ACCESS, ['order' => $this->order->id, 'user' => $this->member->id, 'permission' => 'manage_finance', 'allowed' => true])
            ->assertJsonPath('errors.0.message', 'You can only set price, cost book, materials or comments');
        visibilityGql($this->owner, SET_ORDER_ACCESS, ['order' => $this->order->id, 'user' => $this->owner->id, 'permission' => 'see_price', 'allowed' => false])
            ->assertJsonPath('errors.0.message', 'That person is not a member of this atelier');
        visibilityGql($this->owner, SET_ORDER_ACCESS, ['order' => $this->order->id, 'user' => $this->client->id, 'permission' => 'see_price', 'allowed' => true])
            ->assertJsonPath('errors.0.message', 'That person is not a member of this atelier');
    });

    it('answers a stranger as if the atelier did not exist', function (): void {
        visibilityGql(User::factory()->create(), SET_ORDER_ACCESS, ['order' => $this->order->id, 'user' => $this->member->id, 'permission' => 'see_price', 'allowed' => true])
            ->assertJsonPath('errors.0.message', 'You no longer have access to this atelier');
    });

    it('is refused while the roles switch is off', function (): void {
        app(FeatureSwitches::class)->update(FeatureKey::AtelierRoles, false);

        visibilityGql($this->owner, SET_ORDER_ACCESS, ['order' => $this->order->id, 'user' => $this->member->id, 'permission' => 'see_price', 'allowed' => true])
            ->assertJsonPath('errors.0.message', "This feature isn't available yet");
    });
});

const SET_ORDER_ACCESS = 'mutation ($order: ID!, $user: ID!, $permission: String!, $allowed: Boolean) {
    setOrderMemberPermission(orderId: $order, userId: $user, permission: $permission, allowed: $allowed)
}';

function visibilityJoin(Organization $atelier, User $user, AtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $role->id,
        'joined_at' => now(),
    ]);
}

/**
 * @param  list<string>  $permissions
 */
function visibilityRole(Organization $atelier, string $name, array $permissions): AtelierRole
{
    return $atelier->roles()->create(['name' => $name, 'permissions' => $permissions]);
}

function visibleOrder(Organization $atelier, User $client, array $attributes = []): Order
{
    return Order::factory()->create(array_merge([
        'client_id' => $client->id,
        'designer_id' => $atelier->owner_id,
        'organization_id' => $atelier->id,
        'confirmed_price' => 60000,
    ], $attributes));
}

function visibilityGql(User $user, string $query, array $variables = [], ?string $context = null): TestResponse
{
    $headers = ['Referer' => 'http://localhost:3000/', 'Origin' => 'http://localhost:3000'];
    if ($context !== null) {
        $headers[ResolveActiveContext::HEADER] = $context;
    }

    return test()->actingAs($user, 'web')
        ->withHeaders($headers)
        ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}
