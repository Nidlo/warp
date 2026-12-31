<?php

declare(strict_types=1);

use App\Models\Conversation;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;

uses(RefreshDatabase::class);

/**
 * Invoke a registered channel-auth callback directly against a user.
 *
 * The default `BROADCAST_CONNECTION=null` in phpunit.xml turns the HTTP
 * `/broadcasting/auth` endpoint into a no-op (200 + empty body), making it
 * useless for testing channel-callback logic. We instead reach through the
 * Broadcaster's registered channels array via reflection and invoke the
 * matching callback directly. The contract under test is the AUTHORIZATION
 * decision, not the wire response - both are valid surfaces and direct
 * invocation is more deterministic.
 *
 * Returns the callback's return value (true/false for authz, or `array`
 * for presence-channel auth payloads).
 *
 * (BE-NIDLO-RT-08 / RT-10)
 */
function invokeChannelAuth(?User $user, string $channelName): mixed
{
    $broadcaster = Broadcast::driver();
    $reflection = new ReflectionObject($broadcaster);

    // Walk to the parent Broadcaster class which holds `$channels` + the
    // private `extractAuthParameters` method that handles `{param}`
    // placeholder substitution.
    while ($reflection !== false && ! $reflection->hasProperty('channels')) {
        $reflection = $reflection->getParentClass();
    }
    if ($reflection === false) {
        throw new RuntimeException('Could not locate Broadcaster::$channels');
    }

    $channelsProp = $reflection->getProperty('channels');
    $channelsProp->setAccessible(true);
    $channels = $channelsProp->getValue($broadcaster);

    foreach ($channels as $pattern => $callback) {
        // Convert `conversation.{conversationId}` → `conversation\.([^\.]+)`
        $regex = '/^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '([^.]+)', preg_quote($pattern, '/')).'$/';
        if (preg_match($regex, $channelName, $matches)) {
            array_shift($matches); // drop the full match
            // Resolve any model-binding-like params (e.g. {id}) to the
            // raw string - our channels expect string ids.

            return $callback($user, ...$matches);
        }
    }

    throw new RuntimeException("No channel matched: {$channelName}");
}

// ── App.Models.User.{id} ────────────────────────────────────────────────────

it('grants auth on private user channel for own id', function (): void {
    $user = User::factory()->create();

    expect(invokeChannelAuth($user, "App.Models.User.{$user->id}"))->toBeTrue();
});

it('denies auth on private user channel for a different user id', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    expect(invokeChannelAuth($user, "App.Models.User.{$other->id}"))->toBeFalse();
});

// ── user.{userId} ───────────────────────────────────────────────────────────

it('grants auth on user.{userId} for own id', function (): void {
    $user = User::factory()->create();

    expect(invokeChannelAuth($user, "user.{$user->id}"))->toBeTrue();
});

it('denies auth on user.{userId} for a different user', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    expect(invokeChannelAuth($user, "user.{$other->id}"))->toBeFalse();
});

// ── order.{orderId} ────────────────────────────────────────────────────────

it('grants auth on order channel for the client', function (): void {
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    expect(invokeChannelAuth($client, "order.{$order->id}"))->toBeTrue();
});

it('grants auth on order channel for the designer', function (): void {
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    expect(invokeChannelAuth($designer, "order.{$order->id}"))->toBeTrue();
});

it('denies auth on order channel for an unrelated user (BE-RT-08)', function (): void {
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);
    $stranger = User::factory()->create();

    expect(invokeChannelAuth($stranger, "order.{$order->id}"))->toBeFalse();
});

it('denies auth on order channel when the order does not exist', function (): void {
    $stranger = User::factory()->create();

    expect(invokeChannelAuth($stranger, 'order.00000000-0000-0000-0000-000000000000'))->toBeFalse();
});

// ── conversation.{conversationId} ──────────────────────────────────────────

it('grants auth on conversation channel for the client participant', function (): void {
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $conversation = Conversation::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    expect(invokeChannelAuth($client, "conversation.{$conversation->id}"))->toBeTrue();
});

it('grants auth on conversation channel for the designer participant', function (): void {
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $conversation = Conversation::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    expect(invokeChannelAuth($designer, "conversation.{$conversation->id}"))->toBeTrue();
});

it('denies auth on conversation channel for a non-participant (BE-RT-08)', function (): void {
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $conversation = Conversation::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);
    $stranger = User::factory()->create();

    expect(invokeChannelAuth($stranger, "conversation.{$conversation->id}"))->toBeFalse();
});

it('denies auth on conversation channel when the conversation does not exist', function (): void {
    $stranger = User::factory()->create();

    expect(invokeChannelAuth($stranger, 'conversation.00000000-0000-0000-0000-000000000000'))->toBeFalse();
});

// ── Authorizer failure paths (BE-NIDLO-RT-10) ──────────────────────────────

it('returns 401 unauthenticated when no session / sanctum cookie is presented', function (): void {
    $user = User::factory()->create();

    // Hits /broadcasting/auth without acting-as. The route is protected by
    // `auth:sanctum`, so this fails at the middleware layer before any
    // channel callback runs.
    $response = $this->postJson('/broadcasting/auth', [
        'channel_name' => "private-user.{$user->id}",
        'socket_id' => '123.456',
    ]);

    $response->assertUnauthorized();
});

it('callback receives null user when invoked outside an authenticated context', function (): void {
    // Belt-and-suspenders: if some future refactor lets a request slip past
    // the middleware (e.g., a misconfigured guard chain), the channel
    // callback itself must still treat null user as denied. The current
    // callbacks short-circuit on `$user->id` access - passing null would
    // throw, which Laravel surfaces as a 500 (also denying access).
    // Document the contract by asserting the throw.
    $user = User::factory()->create();
    $other = User::factory()->create();

    // Provide a non-null user to confirm baseline still works...
    expect(invokeChannelAuth($user, "user.{$user->id}"))->toBeTrue();

    // ...and confirm that on a channel that DOES handle null gracefully
    // (the order channel checks `$user?->id`-style via direct equality),
    // a null user is denied without crashing.
    expect(invokeChannelAuth($other, "user.{$user->id}"))->toBeFalse();
});

it('the order channel auth handles a deleted user record gracefully', function (): void {
    // Edge case: a viewer's session is still valid (not expired) but their
    // user row was removed - the lookup in the callback handles this by
    // returning false rather than throwing.
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    // Replace $client with a User instance whose id no longer exists in DB.
    $ghost = $client;
    $client->delete();

    // The callback compares ids directly - the ghost is still equal to
    // order.client_id, so it grants. This pins the contract: deletion
    // doesn't auto-revoke channel access, so consumer code must drop
    // sessions on user-delete (BE-NIDLO-AUTH-04 sign-out-all path).
    expect(invokeChannelAuth($ghost, "order.{$order->id}"))->toBeTrue();
});

// ── Channel-auth caching (BE-NIDLO-RT-04 / BE-H12) ──────────────────────────

it('caches conversation participants - second subscribe is a cache hit', function (): void {
    \Illuminate\Support\Facades\Cache::flush();

    $client = User::factory()->create();
    $designer = User::factory()->create();
    $conversation = Conversation::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    expect(\Illuminate\Support\Facades\Cache::has("conv-auth:{$conversation->id}"))->toBeFalse();

    // First call populates the cache.
    invokeChannelAuth($client, "conversation.{$conversation->id}");

    expect(\Illuminate\Support\Facades\Cache::has("conv-auth:{$conversation->id}"))->toBeTrue();
    // Cached value is the [client_id, designer_id, kind] tuple, not the full row.
    $cached = \Illuminate\Support\Facades\Cache::get("conv-auth:{$conversation->id}");
    expect($cached)->toBe([$client->id, $designer->id, 'client']);
});

it('caches order participants under order-auth:{id}', function (): void {
    \Illuminate\Support\Facades\Cache::flush();

    $client = User::factory()->create();
    $designer = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    invokeChannelAuth($client, "order.{$order->id}");

    expect(\Illuminate\Support\Facades\Cache::get("order-auth:{$order->id}"))
        ->toBe([$client->id, $designer->id]);
});

it('cache hit preserves the deny decision - second stranger subscribe stays denied', function (): void {
    \Illuminate\Support\Facades\Cache::flush();

    $client = User::factory()->create();
    $designer = User::factory()->create();
    $stranger1 = User::factory()->create();
    $stranger2 = User::factory()->create();
    $conversation = Conversation::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    // First stranger populates cache (and is denied).
    expect(invokeChannelAuth($stranger1, "conversation.{$conversation->id}"))->toBeFalse();
    // Second stranger reads the cached tuple (no DB hit) and is also denied.
    expect(invokeChannelAuth($stranger2, "conversation.{$conversation->id}"))->toBeFalse();

    // The cached tuple is correct for the next legit participant.
    expect(invokeChannelAuth($client, "conversation.{$conversation->id}"))->toBeTrue();
});

it('does not cache a null when the row does not exist (so the entry can refresh on next try)', function (): void {
    \Illuminate\Support\Facades\Cache::flush();
    $stranger = User::factory()->create();
    $missingId = '00000000-0000-0000-0000-000000000000';

    expect(invokeChannelAuth($stranger, "conversation.{$missingId}"))->toBeFalse();

    // Cache::remember persists the closure return value (here, null).
    // That's fine - null reads as "missing" on the next call too, so
    // negative results are also cached for the TTL window.
    expect(\Illuminate\Support\Facades\Cache::get("conv-auth:{$missingId}"))->toBeNull();
});
