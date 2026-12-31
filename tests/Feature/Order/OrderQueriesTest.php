<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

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

// ─── N+1 regression: payments + externalPayments eager loads (BE-SEARCH-08) ───

/**
 * Helper to count actual SELECT queries fired during a closure. The
 * paymentSummary accessor on Order touches `payments` + `externalPayments`,
 * so without eager loading every order in the response triggers two extra
 * SELECTs. We measure that by comparing query count vs row count.
 */
function withQueryLog(callable $fn): array
{
    \DB::flushQueryLog();
    \DB::enableQueryLog();
    try {
        $fn();

        return \DB::getQueryLog();
    } finally {
        \DB::disableQueryLog();
    }
}

it('myOrders does not N+1 on payments / externalPayments (BE-SEARCH-08)', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    // 5 orders, each with multiple payments to make sure the eager-load
    // is collapsing to two queries no matter the count. Mix deposit +
    // balance per order so the partial unique index on
    // (order_id, type) WHERE status = 'pending' (BE-H4) doesn't reject
    // the second insert - the test cares about the eager-load shape,
    // not specifically about pending-deposit duplication.
    $orders = Order::factory()
        ->count(5)
        ->create(['client_id' => $client->id, 'designer_id' => $designer->id]);
    foreach ($orders as $o) {
        \App\Models\Payment::factory()->create([
            'order_id' => $o->id,
            'payer_id' => $client->id,
            'type' => 'deposit',
        ]);
        \App\Models\Payment::factory()->create([
            'order_id' => $o->id,
            'payer_id' => $client->id,
            'type' => 'balance',
        ]);
    }

    $log = withQueryLog(function () use ($client) {
        $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
            'query' => '
                query {
                    myOrders {
                        data { id paymentSummary { depositOwed balanceOwed totalPaid } }
                    }
                }
            ',
        ]);
        $response->assertOk();
    });

    // Tally only the SELECTs against payments / external_payments - those
    // are the relations paymentSummary depends on. With proper eager
    // loading: exactly two queries (one per relation) regardless of how
    // many orders are in the result set.
    $paymentsSelects = array_filter($log, fn ($q) => str_contains($q['query'], 'from "payments"'));
    $externalPaymentsSelects = array_filter($log, fn ($q) => str_contains($q['query'], 'from "external_payments"'));

    expect(count($paymentsSelects))->toBeLessThanOrEqual(1);
    expect(count($externalPaymentsSelects))->toBeLessThanOrEqual(1);
});

it('order(id:) does not N+1 on payments / externalPayments via paymentSummary', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $order = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);
    // Three payments: a failed deposit attempt, a successful deposit,
    // and a pending balance - a realistic post-fabric-ready trail
    // that exercises the eager-load without violating the
    // payments_one_pending_per_phase partial unique index (BE-H4).
    \App\Models\Payment::factory()->failed()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'type' => 'deposit',
    ]);
    \App\Models\Payment::factory()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'type' => 'deposit',
    ]);
    \App\Models\Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'type' => 'balance',
    ]);

    $log = withQueryLog(function () use ($client, $order) {
        $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
            'query' => '
                query ($id: ID!) {
                    order(id: $id) {
                        id paymentSummary { depositOwed balanceOwed totalPaid }
                    }
                }
            ',
            'variables' => ['id' => $order->id],
        ]);
        $response->assertOk();
        $response->assertJsonMissingPath('errors');
    });

    $paymentsSelects = array_filter($log, fn ($q) => str_contains($q['query'], 'from "payments"'));
    $externalPaymentsSelects = array_filter($log, fn ($q) => str_contains($q['query'], 'from "external_payments"'));

    // Single order detail = single SELECT per relation, no fan-out.
    expect(count($paymentsSelects))->toBeLessThanOrEqual(1);
    expect(count($externalPaymentsSelects))->toBeLessThanOrEqual(1);
});

it('names the atelier an order belongs to until it closes', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $atelier = Organization::create(['name' => 'Kente House', 'owner_id' => $designer->id, 'country_code' => 'GH']);
    $ofAtelier = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id, 'organization_id' => $atelier->id]);
    $personal = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);
    $atelierId = fn (Order $order) => $this->actingAs($client, 'sanctum')
        ->postJson('/graphql', ['query' => 'query ($id: ID!) { order(id: $id) { atelierId } }', 'variables' => ['id' => $order->id]])
        ->assertJsonMissingPath('errors')
        ->json('data.order.atelierId');

    expect($atelierId($ofAtelier))->toBe($atelier->id)
        ->and($atelierId($personal))->toBeNull();

    $atelier->delete();
    expect($atelierId($ofAtelier))->toBeNull();
});

it('says when the designer has to answer by until they do', function () {
    $this->freezeSecond();
    $order = Order::factory()->create();
    $respondBy = fn () => $this->actingAs($order->client, 'sanctum')
        ->postJson('/graphql', ['query' => 'query ($id: ID!) { order(id: $id) { respondBy } }', 'variables' => ['id' => $order->id]])
        ->assertJsonMissingPath('errors')
        ->json('data.order.respondBy');

    expect(Carbon::parse($respondBy())->equalTo(now()->addDay()))->toBeTrue();

    $offer = $order->offers()->create(['author_id' => $order->client_id, 'amount' => 20_000, 'state' => 'closed']);
    expect($respondBy())->not->toBeNull();

    $offer->update(['author_id' => $order->designer_id]);
    expect($respondBy())->toBeNull();

    $offer->delete();
    $order->update(['status' => 'confirmed']);
    expect($respondBy())->toBeNull();
});

it('loads a timeline entry that nobody made', function () {
    $order = Order::factory()->create();
    $order->updates()->create(['from_status' => 'pending', 'to_status' => 'declined', 'updated_by' => null]);

    $this->actingAs($order->client, 'sanctum')
        ->postJson('/graphql', [
            'query' => 'query ($id: ID!) { order(id: $id) { updates { toStatus updatedBy { id } } } }',
            'variables' => ['id' => $order->id],
        ])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.order.updates', [['toStatus' => 'declined', 'updatedBy' => null]]);
});
