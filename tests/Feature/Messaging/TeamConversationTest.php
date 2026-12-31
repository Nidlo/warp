<?php

declare(strict_types=1);

use App\Enums\ConversationKind;
use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\NotificationType;
use App\Events\MessageSent;
use App\Listeners\CreateMessageNotification;
use App\Models\Conversation;
use App\Models\DesignerProfile;
use App\Models\Message;
use App\Models\Order;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const TEAM_THREAD_START = 'mutation ($orderId: ID!) { startTeamConversation(orderId: $orderId) { id kind clientId designerId } }';
const TEAM_THREAD_SEND = 'mutation ($input: SendMessageInput!) { sendMessage(input: $input) { id conversationId body mediaUrl } }';
const TEAM_THREAD_LIST = '{ myConversations { id kind unreadCount } }';
const TEAM_THREAD_MESSAGES = 'query ($id: ID!) { conversationMessages(conversationId: $id) { data { id body } } }';
const TEAM_THREAD_READ = 'mutation ($id: ID!) { markMessagesRead(conversationId: $id) }';
const TEAM_THREAD_UNREAD = '{ unreadMessagesCount }';

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);

    $this->owner = teamThreadDesigner('Kente');
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->kofi = teamThreadDesigner('Kofi');
    teamThreadJoin($this->atelier, $this->kofi);
    $this->ama = teamThreadDesigner('Ama');
    $this->client = User::factory()->client()->create();
    $this->outsider = teamThreadDesigner('Yaw');

    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->owner->id,
        'organization_id' => $this->atelier->id,
        'status' => 'confirmed',
    ]);
    $this->amaRow = $this->order->assignments()->create([
        'user_id' => $this->ama->id,
        'assigned_by' => $this->owner->id,
        'instructions' => 'Bead the bodice',
    ]);
});

it('lets the designer, an atelier member and an assignee open and use the team thread', function (): void {
    $thread = teamThreadGql($this->kofi, TEAM_THREAD_START, ['orderId' => $this->order->id])
        ->assertJsonMissingPath('errors')
        ->json('data.startTeamConversation');

    expect($thread['kind'])->toBe('team')
        ->and($thread['clientId'])->toBeNull()
        ->and($thread['designerId'])->toBe($this->owner->id);

    foreach ([$this->owner, $this->ama] as $member) {
        expect(teamThreadGql($member, TEAM_THREAD_START, ['orderId' => $this->order->id])->json('data.startTeamConversation.id'))
            ->toBe($thread['id']);
    }

    teamThreadGql($this->ama, TEAM_THREAD_SEND, ['input' => ['conversationId' => $thread['id'], 'mediaUrl' => 'https://ik.imagekit.io/nidlo/bodice.jpg']])
        ->assertJsonMissingPath('errors');

    $bodies = teamThreadGql($this->owner, TEAM_THREAD_MESSAGES, ['id' => $thread['id']])->json('data.conversationMessages.data');
    expect($bodies)->toHaveCount(1);
});

it('keeps the client and outsiders out of the team thread', function (): void {
    $threadId = teamThreadStart($this->order, $this->owner);
    teamThreadGql($this->owner, TEAM_THREAD_SEND, ['input' => ['conversationId' => $threadId, 'body' => 'Use the gold beads']]);

    foreach ([$this->client, $this->outsider] as $stranger) {
        teamThreadGql($stranger, TEAM_THREAD_START, ['orderId' => $this->order->id])
            ->assertJsonPath('errors.0.extensions.validation.orderId.0', 'You are not a participant in this order.');
        teamThreadGql($stranger, TEAM_THREAD_SEND, ['input' => ['conversationId' => $threadId, 'body' => 'Hi']])
            ->assertJsonPath('errors.0.extensions.validation.conversationId.0', 'You are not a participant in this conversation.');
        teamThreadGql($stranger, TEAM_THREAD_MESSAGES, ['id' => $threadId])
            ->assertJsonPath('errors.0.extensions.validation.conversationId.0', 'You are not a participant in this conversation.');
        expect(teamThreadChannelAuth($stranger, "conversation.{$threadId}"))->toBeFalse();
    }

    $clientThreads = collect(teamThreadGql($this->client, TEAM_THREAD_LIST, [])->json('data.myConversations'));
    expect($clientThreads->pluck('id'))->not->toContain($threadId);
});

it('refuses the conversation channel for a team thread so delivery follows the team', function (): void {
    $threadId = teamThreadStart($this->order, $this->owner);

    expect(teamThreadChannelAuth($this->owner, "conversation.{$threadId}"))->toBeFalse()
        ->and(teamThreadChannelAuth($this->kofi, "conversation.{$threadId}"))->toBeFalse();
});

it('broadcasts a team message to the other members only and notifies each', function (): void {
    Event::fake([MessageSent::class]);
    $threadId = teamThreadStart($this->order, $this->owner);

    teamThreadGql($this->kofi, TEAM_THREAD_SEND, ['input' => ['conversationId' => $threadId, 'body' => 'Bodice is done']])
        ->assertJsonMissingPath('errors');

    Event::assertDispatched(MessageSent::class, function (MessageSent $event): bool {
        $channels = collect($event->broadcastOn())->map(fn (PrivateChannel $c) => $c->name)->sort()->values()->all();
        $expected = collect(["private-user.{$this->owner->id}", "private-user.{$this->ama->id}"])->sort()->values()->all();

        expect($channels)->toBe($expected);
        app(CreateMessageNotification::class)->handle($event);

        return true;
    });

    foreach ([$this->owner, $this->ama] as $member) {
        expect($member->notifications()->where('type', NotificationType::MessageReceived)->count())->toBe(1);
    }
    expect($this->kofi->notifications()->count())->toBe(0)
        ->and($this->client->notifications()->count())->toBe(0);
});

it('cuts off a removed member at once', function (): void {
    Event::fake([MessageSent::class]);
    $threadId = teamThreadStart($this->order, $this->owner);

    app(AtelierService::class)->removeMember($this->atelier, $this->owner, $this->kofi->id);

    teamThreadGql($this->owner, TEAM_THREAD_SEND, ['input' => ['conversationId' => $threadId, 'body' => 'New pattern']])
        ->assertJsonMissingPath('errors');

    Event::assertDispatched(MessageSent::class, fn (MessageSent $event): bool => $event->recipientIds === [$this->ama->id]);

    teamThreadGql($this->kofi, TEAM_THREAD_SEND, ['input' => ['conversationId' => $threadId, 'body' => 'Still here?']])
        ->assertJsonPath('errors.0.extensions.validation.conversationId.0', 'You are not a participant in this conversation.');
    expect(collect(teamThreadGql($this->kofi, TEAM_THREAD_LIST, [])->json('data.myConversations'))->pluck('id'))
        ->not->toContain($threadId);
});

it('drops an assignee once their assignment is released', function (): void {
    $threadId = teamThreadStart($this->order, $this->owner);
    $this->amaRow->update(['released_at' => now()]);

    teamThreadGql($this->ama, TEAM_THREAD_MESSAGES, ['id' => $threadId])
        ->assertJsonPath('errors.0.extensions.validation.conversationId.0', 'You are not a participant in this conversation.');
});

it('tracks unread per person in a team thread', function (): void {
    Event::fake([MessageSent::class]);
    $threadId = teamThreadStart($this->order, $this->owner);
    teamThreadGql($this->owner, TEAM_THREAD_SEND, ['input' => ['conversationId' => $threadId, 'body' => 'One']]);
    teamThreadGql($this->owner, TEAM_THREAD_SEND, ['input' => ['conversationId' => $threadId, 'body' => 'Two']]);
    Message::query()->update(['created_at' => now()->subMinute()]);

    expect(teamThreadGql($this->kofi, TEAM_THREAD_UNREAD, [])->json('data.unreadMessagesCount'))->toBe(2)
        ->and(teamThreadGql($this->ama, TEAM_THREAD_UNREAD, [])->json('data.unreadMessagesCount'))->toBe(2)
        ->and(teamThreadGql($this->owner, TEAM_THREAD_UNREAD, [])->json('data.unreadMessagesCount'))->toBe(0);

    teamThreadGql($this->kofi, TEAM_THREAD_READ, ['id' => $threadId])->assertJsonMissingPath('errors');

    $kofiThread = collect(teamThreadGql($this->kofi, TEAM_THREAD_LIST, [])->json('data.myConversations'))->firstWhere('id', $threadId);
    expect($kofiThread['unreadCount'])->toBe(0)
        ->and(teamThreadGql($this->kofi, TEAM_THREAD_UNREAD, [])->json('data.unreadMessagesCount'))->toBe(0)
        ->and(teamThreadGql($this->ama, TEAM_THREAD_UNREAD, [])->json('data.unreadMessagesCount'))->toBe(2)
        ->and(Message::query()->whereNotNull('read_at')->count())->toBe(0);
});

it('keeps the client thread as the order conversation next to the team thread', function (): void {
    Event::fake([MessageSent::class]);
    $teamId = teamThreadStart($this->order, $this->owner);
    $clientThread = teamThreadGql($this->client, TEAM_THREAD_SEND, ['input' => ['orderId' => $this->order->id, 'body' => 'Hello']])
        ->json('data.sendMessage.conversationId');

    expect($clientThread)->not->toBe($teamId)
        ->and(Conversation::find($clientThread)->kind)->toBe(ConversationKind::Client)
        ->and($this->order->refresh()->conversation->id)->toBe($clientThread);

    Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($clientThread): bool {
        $channels = collect($event->broadcastOn())->map(fn (PrivateChannel $c) => $c->name)->all();

        return $channels === ["private-conversation.{$clientThread}", "private-user.{$this->owner->id}"];
    });
    expect(teamThreadChannelAuth($this->client, "conversation.{$clientThread}"))->toBeTrue();
});

function teamThreadDesigner(string $name): User
{
    $user = User::factory()->designer()->create(['first_name' => $name]);
    DesignerProfile::factory()->create(['user_id' => $user->id, 'display_name' => $name]);

    return $user->refresh();
}

function teamThreadJoin(Organization $atelier, User $user): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $atelier->defaultRole(DefaultAtelierRole::Designer)->id,
        'joined_at' => now(),
    ]);
}

function teamThreadStart(Order $order, User $user): string
{
    return teamThreadGql($user, TEAM_THREAD_START, ['orderId' => $order->id])->json('data.startTeamConversation.id');
}

/**
 * @param  array<string, mixed>  $variables
 */
function teamThreadGql(User $user, string $query, array $variables): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}

/** Runs the registered channel-auth callback for a channel name. */
function teamThreadChannelAuth(User $user, string $channelName): mixed
{
    $reflection = new ReflectionObject(Broadcast::driver());
    while (! $reflection->hasProperty('channels')) {
        $reflection = $reflection->getParentClass();
    }
    $channels = $reflection->getProperty('channels')->getValue(Broadcast::driver());

    foreach ($channels as $pattern => $callback) {
        $regex = '/^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '([^.]+)', preg_quote($pattern, '/')).'$/';
        if (preg_match($regex, $channelName, $matches)) {
            array_shift($matches);

            return $callback($user, ...$matches);
        }
    }

    throw new RuntimeException("No channel matched: {$channelName}");
}
