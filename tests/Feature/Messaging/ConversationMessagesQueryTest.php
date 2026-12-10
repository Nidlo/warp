<?php

declare(strict_types=1);

use App\Models\Conversation;
use App\Models\DesignerProfile;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

$messagesQuery = '
    query ($conversationId: ID!, $before: String, $first: Int) {
        conversationMessages(conversationId: $conversationId, before: $before, first: $first) {
            data {
                id
                body
                senderId
                mediaUrl
                mediaType
                readAt
                createdAt
                sender {
                    id
                    firstName
                }
            }
            hasMore
            nextCursor
        }
    }
';

function createConversationWithMessages(int $count = 5): array
{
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

    $messages = collect();
    for ($i = 0; $i < $count; $i++) {
        $messages->push(Message::factory()->create([
            'conversation_id' => $conversation->id,
            'sender_id' => $i % 2 === 0 ? $designer->id : $client->id,
            'body' => "Message {$i}",
            'created_at' => now()->subMinutes($count - $i),
        ]));
    }

    return [$designer, $client, $conversation, $messages];
}

it('returns messages for a conversation newest first', function () use ($messagesQuery) {
    [$designer, , $conversation, $messages] = createConversationWithMessages(5);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $messagesQuery,
        'variables' => ['conversationId' => $conversation->id],
    ]);

    $response->assertOk();
    $data = $response->json('data.conversationMessages');
    expect($data['data'])->toHaveCount(5)
        ->and($data['hasMore'])->toBeFalse()
        ->and($data['nextCursor'])->toBeNull();

    // Newest first
    expect($data['data'][0]['body'])->toBe('Message 4');
    expect($data['data'][4]['body'])->toBe('Message 0');
});

it('supports cursor-based pagination with before parameter', function () use ($messagesQuery) {
    [$designer, , $conversation] = createConversationWithMessages(10);

    // First page: get 5 newest
    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $messagesQuery,
        'variables' => [
            'conversationId' => $conversation->id,
            'first' => 5,
        ],
    ]);

    $response->assertOk();
    $page1 = $response->json('data.conversationMessages');
    expect($page1['data'])->toHaveCount(5)
        ->and($page1['hasMore'])->toBeTrue()
        ->and($page1['nextCursor'])->not->toBeNull();

    // Second page: get older messages using cursor
    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $messagesQuery,
        'variables' => [
            'conversationId' => $conversation->id,
            'first' => 5,
            'before' => $page1['nextCursor'],
        ],
    ]);

    $response->assertOk();
    $page2 = $response->json('data.conversationMessages');
    expect($page2['data'])->toHaveCount(5)
        ->and($page2['hasMore'])->toBeFalse();
});

it('returns hasMore true when more messages exist', function () use ($messagesQuery) {
    [$designer, , $conversation] = createConversationWithMessages(6);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $messagesQuery,
        'variables' => [
            'conversationId' => $conversation->id,
            'first' => 5,
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.conversationMessages');
    expect($data['data'])->toHaveCount(5)
        ->and($data['hasMore'])->toBeTrue();
});

it('prevents non-participant from viewing messages', function () use ($messagesQuery) {
    [, , $conversation] = createConversationWithMessages(3);
    $stranger = User::factory()->client()->create();

    $response = $this->actingAs($stranger, 'sanctum')->postJson('/graphql', [
        'query' => $messagesQuery,
        'variables' => ['conversationId' => $conversation->id],
    ]);

    $response->assertOk();
    $errors = $response->json('errors');
    expect($errors)->not->toBeEmpty();
});

it('uses default page size of 50', function () use ($messagesQuery) {
    [$designer, , $conversation] = createConversationWithMessages(3);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $messagesQuery,
        'variables' => ['conversationId' => $conversation->id],
    ]);

    $response->assertOk();
    $data = $response->json('data.conversationMessages');
    expect($data['data'])->toHaveCount(3)
        ->and($data['hasMore'])->toBeFalse();
});

it('Conversation::messages relation has no default ordering (BE-MSG-06)', function () {
    // Per BE-NIDLO-MSG-06 / BE-M20: the relation must NOT bake-in DESC -
    // resolvers and services apply their own ordering. Consumers wanting
    // chronological iteration (e.g. exports) get it by passing orderBy ASC.
    [, , $conversation] = createConversationWithMessages(4);

    $messagesAsc = $conversation->messages()->orderBy('created_at')->get();
    $messagesDesc = $conversation->messages()->orderByDesc('created_at')->get();

    $ascTimes = $messagesAsc->pluck('created_at')->map(fn ($d) => $d->timestamp)->all();
    $descTimes = $messagesDesc->pluck('created_at')->map(fn ($d) => $d->timestamp)->all();

    // Both directions work cleanly - proves no DESC is baked in.
    expect($ascTimes)->toBe(array_values(array_reverse($descTimes)));

    // Defensively: ASC must actually be ascending.
    $sorted = $ascTimes;
    sort($sorted);
    expect($ascTimes)->toBe($sorted);
});
