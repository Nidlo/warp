<?php

declare(strict_types=1);

use App\Events\MessagesRead;
use App\Models\Conversation;
use App\Models\DesignerProfile;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

$markReadMutation = '
    mutation ($conversationId: ID!) {
        markMessagesRead(conversationId: $conversationId)
    }
';

function setupConversationWithMessages(): array
{
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);
    $client = User::factory()->client()->create();

    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 40000,
    ]);

    $conversation = Conversation::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    // Designer sent 3 unread messages
    Message::factory()->count(3)->create([
        'conversation_id' => $conversation->id,
        'sender_id' => $designer->id,
        'read_at' => null,
    ]);

    // Client sent 1 unread message
    Message::factory()->create([
        'conversation_id' => $conversation->id,
        'sender_id' => $client->id,
        'read_at' => null,
    ]);

    return [$designer, $client, $conversation];
}

it('marks unread messages from other participant as read', function () use ($markReadMutation) {
    Event::fake([MessagesRead::class]);

    [$designer, $client, $conversation] = setupConversationWithMessages();

    // Client marks read → should mark the 3 designer messages as read
    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => $markReadMutation,
        'variables' => ['conversationId' => $conversation->id],
    ]);

    $response->assertOk();
    expect($response->json('data.markMessagesRead'))->toBeTrue();

    // The 3 designer messages should now be read
    $unreadForClient = Message::where('conversation_id', $conversation->id)
        ->where('sender_id', $designer->id)
        ->whereNull('read_at')
        ->count();
    expect($unreadForClient)->toBe(0);

    // The 1 client message should still be unread (own messages)
    $unreadForDesigner = Message::where('conversation_id', $conversation->id)
        ->where('sender_id', $client->id)
        ->whereNull('read_at')
        ->count();
    expect($unreadForDesigner)->toBe(1);

    Event::assertDispatched(MessagesRead::class);
});

it('does not affect already-read messages', function () use ($markReadMutation) {
    Event::fake([MessagesRead::class]);

    [$designer, $client, $conversation] = setupConversationWithMessages();

    // Mark one message as already read
    $message = Message::where('conversation_id', $conversation->id)
        ->where('sender_id', $designer->id)
        ->first();
    $readTime = now()->subHour();
    $message->update(['read_at' => $readTime]);

    $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => $markReadMutation,
        'variables' => ['conversationId' => $conversation->id],
    ]);

    // The pre-read message should keep its original read_at
    $message->refresh();
    expect($message->read_at->toDateTimeString())->toBe($readTime->toDateTimeString());
});

it('prevents non-participant from marking messages as read', function () use ($markReadMutation) {
    [, , $conversation] = setupConversationWithMessages();
    $stranger = User::factory()->client()->create();

    $response = $this->actingAs($stranger, 'sanctum')->postJson('/graphql', [
        'query' => $markReadMutation,
        'variables' => ['conversationId' => $conversation->id],
    ]);

    $response->assertOk();
    $errors = $response->json('errors');
    expect($errors)->not->toBeEmpty();
});

it('handles marking read on conversation with no unread messages', function () use ($markReadMutation) {
    Event::fake([MessagesRead::class]);

    [$designer, $client, $conversation] = setupConversationWithMessages();

    // Mark all designer messages as read first
    Message::where('conversation_id', $conversation->id)
        ->where('sender_id', $designer->id)
        ->update(['read_at' => now()]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => $markReadMutation,
        'variables' => ['conversationId' => $conversation->id],
    ]);

    $response->assertOk();
    expect($response->json('data.markMessagesRead'))->toBeTrue();

    // MessagesRead should NOT be dispatched when count is 0
    Event::assertNotDispatched(MessagesRead::class);
});
