<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('returns client orders via myOrders', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    Order::factory()->count(3)->create(['client_id' => $client->id, 'designer_id' => $designer->id]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query { myOrders { data { id clientId } paginatorInfo { count hasMorePages } } }
        ',
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.myOrders.data'))->toHaveCount(3);
    expect($response->json('data.myOrders.paginatorInfo.count'))->toBe(3);
});

it('returns designer orders via myOrders', function () {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $client = User::factory()->client()->create();
    Order::factory()->count(2)->create(['client_id' => $client->id, 'designer_id' => $designer->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query { myOrders { data { id designerId } paginatorInfo { count } } }
        ',
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.myOrders.data'))->toHaveCount(2);
});

it('filters myOrders by status', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    Order::factory()->count(2)->create(['client_id' => $client->id, 'designer_id' => $designer->id, 'status' => 'pending']);
    Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id, 'status' => 'confirmed', 'confirmed_price' => 30000]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($status: String) { myOrders(status: $status) { data { id status } paginatorInfo { count } } }
        ',
        'variables' => ['status' => 'pending'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.myOrders.data'))->toHaveCount(2);
});

it('paginates myOrders correctly', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    Order::factory()->count(5)->create(['client_id' => $client->id, 'designer_id' => $designer->id]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query { myOrders(first: 2) { data { id } paginatorInfo { count hasMorePages } } }
        ',
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.myOrders.data'))->toHaveCount(2);
    expect($response->json('data.myOrders.paginatorInfo.hasMorePages'))->toBeTrue();
});

it('returns order detail for a participant', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $order = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($id: ID!) {
                order(id: $id) { id status budgetMin budgetMax client { id } designer { id } }
            }
        ',
        'variables' => ['id' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.order');
    expect($data['id'])->toBe($order->id);
    expect($data['client']['id'])->toBe($client->id);
    expect($data['designer']['id'])->toBe($designer->id);
});

it('denies order detail to non-participant', function () {
    $stranger = User::factory()->client()->create();
    $order = Order::factory()->create();

    $response = $this->actingAs($stranger, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($id: ID!) { order(id: $id) { id } }
        ',
        'variables' => ['id' => $order->id],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('returns order timeline in chronological order', function () {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $client = User::factory()->client()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => 'fabric_ready',
        'confirmed_price' => 50000,
    ]);

    $order->updates()->create([
        'from_status' => 'pending',
        'to_status' => 'confirmed',
        'notes' => 'Accepted.',
        'updated_by' => $designer->id,
        'created_at' => now()->subHour(),
    ]);
    $order->updates()->create([
        'from_status' => 'confirmed',
        'to_status' => 'fabric_ready',
        'notes' => 'Fabric sourced.',
        'updated_by' => $designer->id,
        'created_at' => now(),
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($orderId: ID!) {
                orderTimeline(orderId: $orderId) { fromStatus toStatus notes createdAt }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $timeline = $response->json('data.orderTimeline');
    expect($timeline)->toHaveCount(2);
    expect($timeline[0]['toStatus'])->toBe('confirmed');
    expect($timeline[1]['toStatus'])->toBe('fabric_ready');
});

it('requires authentication for order queries', function () {
    $response = $this->postJson('/graphql', [
        'query' => 'query { myOrders { data { id } paginatorInfo { count } } }',
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});
