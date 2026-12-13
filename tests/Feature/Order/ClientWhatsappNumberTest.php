<?php

declare(strict_types=1);

use App\Models\ContactChannel;
use App\Models\DeliveryLog;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->designer = User::factory()->designer()->create();
    RateLimiter::clear('whatsapp-manual:'.$this->designer->id);
});

function whatsappNumberFor(User $viewer, Order $order): ?string
{
    return test()->actingAs($viewer, 'sanctum')->postJson('/graphql', [
        'query' => 'query ($id: ID!) { order(id: $id) { clientWhatsappNumber } }',
        'variables' => ['id' => $order->id],
    ])->json('data.order.clientWhatsappNumber');
}

function walkInOrder(User $designer): Order
{
    return Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_phone' => '+233501234567',
        'client_name' => 'Yaa Asantewaa',
        'status' => 'sewing',
    ]);
}

function linkedClient(array $attributes = [], bool $whatsappOn = true): User
{
    $client = User::factory()->client()->create([
        'phone' => '+233241234567',
        'phone_verified_at' => now(),
        ...$attributes,
    ]);
    if ($whatsappOn) {
        ContactChannel::factory()->whatsapp()->for($client)->create(['identifier' => '+233241234567', 'is_primary' => true]);
    }

    return $client;
}

function logSend(User $actor, Order $order): array
{
    return test()->actingAs($actor, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($id: ID!) { logManualWhatsappSend(orderId: $id) }',
        'variables' => ['id' => $order->id],
    ])->json();
}

it('gives the designer a walk-in client number as digits', function (): void {
    expect(whatsappNumberFor($this->designer, walkInOrder($this->designer)))->toBe('233501234567');
});

it('gives the designer a linked client number when they take order updates on whatsapp', function (): void {
    $client = linkedClient();
    $order = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $this->designer->id]);

    expect(whatsappNumberFor($this->designer, $order))->toBe('233241234567');
});

it('hides a linked client number without a verified phone or with whatsapp off', function (): void {
    $unverified = linkedClient(['phone_verified_at' => null]);
    $off = linkedClient(['phone' => '+233241234568'], whatsappOn: false);

    foreach ([$unverified, $off] as $client) {
        $order = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $this->designer->id]);
        expect(whatsappNumberFor($this->designer, $order))->toBeNull();
    }
});

it('never shows the number to the client or anyone else', function (): void {
    $client = linkedClient();
    $order = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $this->designer->id]);

    expect(whatsappNumberFor($client, $order))->toBeNull();
});

it('logs a manual whatsapp send for a linked client', function (): void {
    $client = linkedClient();
    $order = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $this->designer->id]);

    expect(logSend($this->designer, $order)['data']['logManualWhatsappSend'])->toBeTrue();

    $log = DeliveryLog::query()->sole();
    expect($log->user_id)->toBe($client->id)
        ->and($log->channel)->toBe('whatsapp_manual')
        ->and($log->category)->toBe('orders')
        ->and($log->cost_estimate_minor)->toBe(0)
        ->and($log->notification_id)->toBeNull();
});

it('logs a manual whatsapp send for a walk-in client with no user', function (): void {
    logSend($this->designer, walkInOrder($this->designer));

    expect(DeliveryLog::query()->sole()->user_id)->toBeNull();
});

it('refuses anyone but the order designer', function (): void {
    $order = walkInOrder($this->designer);
    $stranger = User::factory()->designer()->create();

    expect(logSend($stranger, $order)['errors'][0]['message'])->toBe('Order not found.')
        ->and(DeliveryLog::query()->count())->toBe(0);
});

it('allows thirty logs an hour', function (): void {
    $order = walkInOrder($this->designer);
    foreach (range(1, 30) as $_) {
        RateLimiter::hit('whatsapp-manual:'.$this->designer->id, 3600);
    }

    expect(logSend($this->designer, $order)['errors'][0]['message'])->toBe('Too many attempts. Please try again later.');
});
