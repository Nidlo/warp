<?php

declare(strict_types=1);

use App\Enums\NotificationType;
use App\Events\NotificationCreated;
use App\Jobs\DeliverNotification;
use App\Jobs\SendPushNotification;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Notification\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function conversationWithHiddenMessage(): array
{
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $conversation = Conversation::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);

    $kept = Message::factory()->create(['conversation_id' => $conversation->id, 'created_at' => now()->subMinute()]);
    $hidden = Message::factory()->create(['conversation_id' => $conversation->id, 'is_hidden' => true, 'hidden_at' => now()]);

    return compact('client', 'designer', 'conversation', 'kept', 'hidden');
}

it('leaves hidden messages out of the conversation', function () {
    ['client' => $client, 'conversation' => $conversation, 'kept' => $kept] = conversationWithHiddenMessage();

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => 'query ($id: ID!) { conversationMessages(conversationId: $id) { data { id } } }',
        'variables' => ['id' => $conversation->id],
    ]);

    expect(collect($response->json('data.conversationMessages.data'))->pluck('id')->all())->toBe([$kept->id]);
});

it('does not preview or count a hidden message', function () {
    ['client' => $client, 'conversation' => $conversation, 'kept' => $kept] = conversationWithHiddenMessage();

    expect($conversation->latestMessage()->first()->id)->toBe($kept->id);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '{ unreadMessagesCount }',
    ]);

    expect($response->json('data.unreadMessagesCount'))->toBe(1);
});

it('holds push until quiet hours end but updates the in-app badge now', function () {
    Event::fake([NotificationCreated::class]);
    Queue::fake();
    $user = User::factory()->client()->create([
        'fcm_token' => 'fake-token',
        'quiet_hours_start' => now()->subHour()->format('H:i'),
        'quiet_hours_end' => now()->addHour()->format('H:i'),
    ]);

    app(NotificationService::class)->send($user, NotificationType::OrderCreated, 'New order', 'Body');

    Event::assertDispatched(NotificationCreated::class);
    Queue::assertNotPushed(SendPushNotification::class);
    Queue::assertPushed(DeliverNotification::class, fn (DeliverNotification $job) => $job->delay !== null);
});

it('delivers a held notification once quiet hours are over', function () {
    Queue::fake();
    $user = User::factory()->client()->create([
        'fcm_token' => 'fake-token',
        'quiet_hours_start' => now()->subHours(3)->format('H:i'),
        'quiet_hours_end' => now()->subHour()->format('H:i'),
    ]);
    $notification = $user->notifications()->create([
        'type' => NotificationType::OrderCreated,
        'title' => 'New order',
        'body' => 'Body',
    ]);

    (new DeliverNotification($notification->id))->handle(app(NotificationService::class));

    Queue::assertPushed(SendPushNotification::class);
});

it('keeps the email opt-out when push and SMS preferences are saved', function () {
    $user = User::factory()->client()->create([
        'notification_preferences' => ['order_created' => ['email' => false]],
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($input: NotificationPreferencesInput!) { updateNotificationPreferences(input: $input) { orderCreated { push sms } } }',
        'variables' => ['input' => ['orderCreated' => ['push' => true, 'sms' => false]]],
    ])->assertOk();

    expect($user->fresh()->notification_preferences['order_created'])
        ->toEqual(['email' => false, 'push' => true, 'sms' => false]);
});
