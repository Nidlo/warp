<?php

declare(strict_types=1);

use App\Models\Conversation;
use App\Models\DesignerProfile;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

$myConversationsQuery = '
    query {
        myConversations {
            id
            orderId
            designerId
            clientId
            lastMessageAt
            unreadCount
            order {
                id
                blueprint
            }
            designer {
                id
                firstName
            }
            client {
                id
                firstName
            }
            latestMessage {
                id
                body
                createdAt
            }
        }
    }
';

$unreadCountQuery = '
    query {
        unreadMessagesCount
    }
';

it('returns conversations for the authenticated user sorted by recency', function () use ($myConversationsQuery) {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);
    $client = User::factory()->client()->create();

    $order1 = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);
    $order2 = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 40000,
    ]);

    $conv1 = Conversation::factory()->create([
        'order_id' => $order1->id,
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'last_message_at' => now()->subHour(),
    ]);
    $conv2 = Conversation::factory()->create([
        'order_id' => $order2->id,
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'last_message_at' => now(),
    ]);

    Message::factory()->create([
        'conversation_id' => $conv2->id,
        'sender_id' => $designer->id,
        'body' => 'Latest message',
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $myConversationsQuery,
    ]);

    $response->assertOk();
    $data = $response->json('data.myConversations');
    expect($data)->toHaveCount(2)
        ->and($data[0]['id'])->toBe($conv2->id)
        ->and($data[1]['id'])->toBe($conv1->id);
});

it('includes unread count per conversation', function () use ($myConversationsQuery) {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);
    $client = User::factory()->client()->create();

    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    $conversation = Conversation::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    // 2 unread messages from client
    Message::factory()->count(2)->create([
        'conversation_id' => $conversation->id,
        'sender_id' => $client->id,
        'read_at' => null,
    ]);

    // 1 read message from client
    Message::factory()->create([
        'conversation_id' => $conversation->id,
        'sender_id' => $client->id,
        'read_at' => now(),
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $myConversationsQuery,
    ]);

    $response->assertOk();
    $data = $response->json('data.myConversations');
    expect($data[0]['unreadCount'])->toBe(2);
});

it('does not return conversations for other users', function () use ($myConversationsQuery) {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);
    $client = User::factory()->client()->create();
    $stranger = User::factory()->client()->create();

    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    Conversation::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    $response = $this->actingAs($stranger, 'sanctum')->postJson('/graphql', [
        'query' => $myConversationsQuery,
    ]);

    $response->assertOk();
    $data = $response->json('data.myConversations');
    expect($data)->toHaveCount(0);
});

it('returns empty array when user has no conversations', function () use ($myConversationsQuery) {
    $user = User::factory()->client()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => $myConversationsQuery,
    ]);

    $response->assertOk();
    $data = $response->json('data.myConversations');
    expect($data)->toHaveCount(0);
});

it('returns total unread messages count across all conversations', function () use ($unreadCountQuery) {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);
    $client1 = User::factory()->client()->create();
    $client2 = User::factory()->client()->create();

    $order1 = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client1->id,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);
    $order2 = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client2->id,
        'status' => 'confirmed',
        'confirmed_price' => 40000,
    ]);

    $conv1 = Conversation::factory()->create([
        'order_id' => $order1->id,
        'designer_id' => $designer->id,
        'client_id' => $client1->id,
    ]);
    $conv2 = Conversation::factory()->create([
        'order_id' => $order2->id,
        'designer_id' => $designer->id,
        'client_id' => $client2->id,
    ]);

    // 2 unread from client1 + 3 unread from client2 = 5 total
    Message::factory()->count(2)->create([
        'conversation_id' => $conv1->id,
        'sender_id' => $client1->id,
        'read_at' => null,
    ]);
    Message::factory()->count(3)->create([
        'conversation_id' => $conv2->id,
        'sender_id' => $client2->id,
        'read_at' => null,
    ]);

    // Designer's own messages should not count
    Message::factory()->create([
        'conversation_id' => $conv1->id,
        'sender_id' => $designer->id,
        'read_at' => null,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $unreadCountQuery,
    ]);

    $response->assertOk();
    expect($response->json('data.unreadMessagesCount'))->toBe(5);
});
