<?php

declare(strict_types=1);

use App\Events\MessageSent;
use App\Models\Conversation;
use App\Models\DesignerProfile;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

function createDesigner(): User
{
    $user = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $user->id, 'is_accepting_orders' => true]);

    return $user;
}

function createOrderWithClient(User $designer): array
{
    $client = User::factory()->client()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 50000,
    ]);

    return [$order, $client];
}

$sendMessageMutation = '
    mutation ($input: SendMessageInput!) {
        sendMessage(input: $input) {
            id
            conversationId
            senderId
            body
            mediaUrl
            mediaType
            createdAt
            sender {
                id
                firstName
            }
        }
    }
';

it('allows designer to send a text message via orderId', function () use ($sendMessageMutation) {
    Event::fake([MessageSent::class]);

    $designer = createDesigner();
    [$order, $client] = createOrderWithClient($designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $sendMessageMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'body' => 'Hello, your fabric is ready!',
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.sendMessage');
    expect($data['body'])->toBe('Hello, your fabric is ready!')
        ->and($data['senderId'])->toBe($designer->id)
        ->and($data['conversationId'])->not->toBeNull();

    // Conversation auto-created
    $this->assertDatabaseHas('conversations', [
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    Event::assertDispatched(MessageSent::class);
});

it('allows client to send a text message', function () use ($sendMessageMutation) {
    Event::fake([MessageSent::class]);

    $designer = createDesigner();
    [$order, $client] = createOrderWithClient($designer);
    $conversation = Conversation::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => $sendMessageMutation,
        'variables' => [
            'input' => [
                'conversationId' => $conversation->id,
                'body' => 'When will it be ready?',
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.sendMessage');
    expect($data['body'])->toBe('When will it be ready?')
        ->and($data['senderId'])->toBe($client->id);

    Event::assertDispatched(MessageSent::class);
});

it('auto-creates conversation when sending via orderId', function () use ($sendMessageMutation) {
    Event::fake([MessageSent::class]);

    $designer = createDesigner();
    [$order] = createOrderWithClient($designer);

    $this->assertDatabaseMissing('conversations', ['order_id' => $order->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $sendMessageMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'body' => 'Starting work on your order.',
            ],
        ],
    ]);

    $response->assertOk();
    $this->assertDatabaseHas('conversations', ['order_id' => $order->id]);
});

it('sends a photo message with media_url', function () use ($sendMessageMutation) {
    Event::fake([MessageSent::class]);

    $designer = createDesigner();
    [$order] = createOrderWithClient($designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $sendMessageMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'mediaUrl' => 'https://ik.imagekit.io/snad/orders/photo1.jpg',
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.sendMessage');
    expect($data['mediaUrl'])->toBe('https://ik.imagekit.io/snad/orders/photo1.jpg')
        ->and($data['mediaType'])->toBe('image');
});

it('rejects message without body or media', function () use ($sendMessageMutation) {
    $designer = createDesigner();
    [$order] = createOrderWithClient($designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $sendMessageMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
            ],
        ],
    ]);

    $response->assertOk();
    $errors = $response->json('errors');
    expect($errors)->not->toBeEmpty();
});

it('prevents non-participant from sending a message', function () use ($sendMessageMutation) {
    $designer = createDesigner();
    [$order] = createOrderWithClient($designer);
    $stranger = User::factory()->client()->create();

    $response = $this->actingAs($stranger, 'sanctum')->postJson('/graphql', [
        'query' => $sendMessageMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'body' => 'I should not be able to send this.',
            ],
        ],
    ]);

    $response->assertOk();
    $errors = $response->json('errors');
    expect($errors)->not->toBeEmpty();
});

it('updates conversation last_message_at on send', function () use ($sendMessageMutation) {
    Event::fake([MessageSent::class]);

    $designer = createDesigner();
    [$order, $client] = createOrderWithClient($designer);
    $conversation = Conversation::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'last_message_at' => now()->subDay(),
    ]);

    $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $sendMessageMutation,
        'variables' => [
            'input' => [
                'conversationId' => $conversation->id,
                'body' => 'Update check',
            ],
        ],
    ]);

    $conversation->refresh();
    expect($conversation->last_message_at->isToday())->toBeTrue();
});

it('rejects sending to non-existent conversation', function () use ($sendMessageMutation) {
    $designer = createDesigner();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $sendMessageMutation,
        'variables' => [
            'input' => [
                'conversationId' => '00000000-0000-0000-0000-000000000000',
                'body' => 'To nowhere',
            ],
        ],
    ]);

    $response->assertOk();
    $errors = $response->json('errors');
    expect($errors)->not->toBeEmpty();
});

it('rejects sending to order without linked client', function () use ($sendMessageMutation) {
    $designer = createDesigner();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => null,
        'is_internal' => true,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $sendMessageMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'body' => 'Cannot message walk-in',
            ],
        ],
    ]);

    $response->assertOk();
    $errors = $response->json('errors');
    expect($errors)->not->toBeEmpty();
});
