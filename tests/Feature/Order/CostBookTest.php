<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The blueprint_options seed provides the `item_type` whitelist that
    // AddItem validates against. Without it every addItem call would 422
    // on "isn't a known item type".
    $this->seed(\Database\Seeders\BlueprintOptionSeeder::class);
});

function createConfirmedOrder(?User $client = null, ?User $designer = null): Order
{
    $client ??= User::factory()->client()->create();
    $designer ??= User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => 'confirmed',
        'confirmed_price' => 50000,
    ]);
}

it('allows designer to add an item to own order', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: AddItemInput!) {
                addItem(input: $input) { id itemType name unitCost quantity totalCost isPurchased }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'itemType' => 'material',
                'name' => 'Ankara Fabric',
                'unitCost' => 8000,
                'quantity' => 3,
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.addItem');
    expect($data['itemType'])->toBe('material');
    expect($data['name'])->toBe('Ankara Fabric');
    expect($data['unitCost'])->toBe(8000);
    expect($data['quantity'])->toBe(3);
    expect($data['totalCost'])->toBe(24000);
    expect($data['isPurchased'])->toBeFalse();
});

it('defaults item_type to "material" when omitted (back-compat for legacy callers)', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: AddItemInput!) {
                addItem(input: $input) { itemType }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'name' => 'Thread',
                'unitCost' => 500,
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.addItem.itemType'))->toBe('material');
});

it('persists description and metadata on the item', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: AddItemInput!) {
                addItem(input: $input) {
                    description
                    metadata { label value }
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'itemType' => 'tool',
                'name' => 'Tracing wheel',
                'description' => 'For marking dart legs on lace overlay.',
                'metadata' => [
                    ['label' => 'Supplier', 'value' => 'Makola Market'],
                    ['label' => 'Brand', 'value' => 'Singer'],
                ],
                'unitCost' => 1500,
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.addItem');
    expect($data['description'])->toBe('For marking dart legs on lace overlay.');
    expect($data['metadata'])->toBe([
        ['label' => 'Supplier', 'value' => 'Makola Market'],
        ['label' => 'Brand', 'value' => 'Singer'],
    ]);
});

it('rejects an unknown item_type', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: AddItemInput!) {
                addItem(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'itemType' => 'not_a_real_type',
                'name' => 'Whatever',
                'unitCost' => 100,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('caps metadata entries at 10 per item', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);

    $eleven = collect(range(1, 11))
        ->map(fn (int $i) => ['label' => "K{$i}", 'value' => "V{$i}"])
        ->all();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: AddItemInput!) {
                addItem(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'itemType' => 'material',
                'name' => 'X',
                'unitCost' => 100,
                'metadata' => $eleven,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('rejects metadata labels/values that exceed length caps', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: AddItemInput!) {
                addItem(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'itemType' => 'material',
                'name' => 'X',
                'unitCost' => 100,
                'metadata' => [
                    ['label' => 'Supplier', 'value' => str_repeat('a', 201)],
                ],
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('still accepts the deprecated addMaterial alias (one-release back-compat)', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: AddMaterialInput!) {
                addMaterial(input: $input) { id itemType name }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'name' => 'Legacy Lace',
                'unitCost' => 1200,
                'quantity' => 1,
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.addMaterial');
    expect($data['itemType'])->toBe('material');
    expect($data['name'])->toBe('Legacy Lace');
});

it('toggles purchased status using the new itemId param', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);
    $item = OrderItem::factory()->create([
        'order_id' => $order->id,
        'is_purchased' => false,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($itemId: ID!) {
                togglePurchased(itemId: $itemId) { id isPurchased }
            }
        ',
        'variables' => ['itemId' => $item->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.togglePurchased.isPurchased'))->toBeTrue();
});

it('still accepts togglePurchased with the deprecated materialId param', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);
    $item = OrderItem::factory()->create(['order_id' => $order->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($materialId: ID!) {
                togglePurchased(materialId: $materialId) { id isPurchased }
            }
        ',
        'variables' => ['materialId' => $item->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
});

it('removes an item from the order', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);
    $item = OrderItem::factory()->create(['order_id' => $order->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($itemId: ID!) {
                removeItem(itemId: $itemId)
            }
        ',
        'variables' => ['itemId' => $item->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.removeItem'))->toBeTrue();
    expect(OrderItem::find($item->id))->toBeNull();
});

it('prevents non-designer from adding an item', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrder(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: AddItemInput!) {
                addItem(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'itemType' => 'material',
                'name' => 'Thread',
                'unitCost' => 500,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('calculates profit summary correctly (itemCount + totalItemCost)', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);

    OrderItem::factory()->create(['order_id' => $order->id, 'name' => 'Fabric', 'unit_cost' => 8000, 'quantity' => 2, 'is_purchased' => true]);
    OrderItem::factory()->create(['order_id' => $order->id, 'name' => 'Thread', 'unit_cost' => 500, 'quantity' => 3, 'is_purchased' => false]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($orderId: ID!) {
                orderProfitSummary(orderId: $orderId) {
                    totalItemCost confirmedPrice profit marginPercent itemCount purchasedCount
                }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.orderProfitSummary');
    // 8000*2 + 500*3 = 16000 + 1500 = 17500
    expect($data['totalItemCost'])->toBe(17500);
    expect($data['confirmedPrice'])->toBe(50000);
    expect($data['profit'])->toBe(32500);
    expect((float) $data['marginPercent'])->toBe(65.0);
    expect($data['itemCount'])->toBe(2);
    expect($data['purchasedCount'])->toBe(1);
});

it('still serves materialCount + totalMaterialCost as deprecated aliases', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);
    OrderItem::factory()->count(2)->create(['order_id' => $order->id, 'unit_cost' => 1000, 'quantity' => 1]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($orderId: ID!) {
                orderProfitSummary(orderId: $orderId) {
                    materialCount totalMaterialCost
                }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.orderProfitSummary.materialCount'))->toBe(2);
    expect($response->json('data.orderProfitSummary.totalMaterialCost'))->toBe(2000);
});

it('prevents non-designer from viewing profit summary', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrder(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($orderId: ID!) {
                orderProfitSummary(orderId: $orderId) { totalItemCost }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});
