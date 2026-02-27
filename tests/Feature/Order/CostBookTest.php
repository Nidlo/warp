<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderMaterial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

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

it('allows designer to add material to own order', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: AddMaterialInput!) {
                addMaterial(input: $input) { id name unitCost quantity totalCost isPurchased }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'name' => 'Ankara Fabric',
                'unitCost' => 8000,
                'quantity' => 3,
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.addMaterial');
    expect($data['name'])->toBe('Ankara Fabric');
    expect($data['unitCost'])->toBe(8000);
    expect($data['quantity'])->toBe(3);
    expect($data['totalCost'])->toBe(24000);
    expect($data['isPurchased'])->toBeFalse();
});

it('toggles purchased status of a material', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);
    $material = OrderMaterial::factory()->create([
        'order_id' => $order->id,
        'is_purchased' => false,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($materialId: ID!) {
                togglePurchased(materialId: $materialId) { id isPurchased }
            }
        ',
        'variables' => ['materialId' => $material->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.togglePurchased.isPurchased'))->toBeTrue();
});

it('removes a material from order', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);
    $material = OrderMaterial::factory()->create(['order_id' => $order->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($materialId: ID!) {
                removeMaterial(materialId: $materialId)
            }
        ',
        'variables' => ['materialId' => $material->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.removeMaterial'))->toBeTrue();
    expect(OrderMaterial::find($material->id))->toBeNull();
});

it('prevents non-designer from adding material', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrder(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: AddMaterialInput!) {
                addMaterial(input: $input) { id }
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

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('calculates profit summary correctly', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrder(designer: $designer);

    OrderMaterial::factory()->create(['order_id' => $order->id, 'name' => 'Fabric', 'unit_cost' => 8000, 'quantity' => 2, 'is_purchased' => true]);
    OrderMaterial::factory()->create(['order_id' => $order->id, 'name' => 'Thread', 'unit_cost' => 500, 'quantity' => 3, 'is_purchased' => false]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($orderId: ID!) {
                orderProfitSummary(orderId: $orderId) {
                    totalMaterialCost confirmedPrice profit marginPercent materialCount purchasedCount
                }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.orderProfitSummary');
    // 8000*2 + 500*3 = 16000 + 1500 = 17500
    expect($data['totalMaterialCost'])->toBe(17500);
    expect($data['confirmedPrice'])->toBe(50000);
    expect($data['profit'])->toBe(32500);
    expect((float) $data['marginPercent'])->toBe(65.0);
    expect($data['materialCount'])->toBe(2);
    expect($data['purchasedCount'])->toBe(1);
});

it('prevents non-designer from viewing profit summary', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrder(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($orderId: ID!) {
                orderProfitSummary(orderId: $orderId) { totalMaterialCost }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});
