<?php

declare(strict_types=1);

use App\Enums\PayoutStatus;
use App\Models\ExternalPayment;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * BE-NIDLO-EARN-DASH-02 - the 5-bucket dashboard earnings panel.
 *
 * Replaces the 3-window summary. Returns five mutually-exclusive
 * buckets covering every source of designer earnings (or
 * unrealised-but-owed earnings); the FE composes the headline
 * net by summing the buckets the designer has toggled on. This
 * test suite locks the bucket boundaries so future schema changes
 * don't silently re-route money between buckets.
 */
function earnDashQuery(User $actor): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($actor, 'sanctum')->postJson('/graphql', [
        'query' => '
            query DesignerEarningsDashboard {
                designerEarningsDashboard {
                    buckets {
                        bucket
                        thisMonth { count netPesewas }
                        allTime   { count netPesewas }
                    }
                    recent {
                        id bucket orderId netPesewas requiresAction
                    }
                }
            }
        ',
    ]);
}

/**
 * Pluck a single bucket summary from the response by name.
 *
 * @param  array<int, array<string, mixed>>  $buckets
 * @return array<string, mixed>
 */
function earnDashBucket(array $buckets, string $name): array
{
    foreach ($buckets as $b) {
        if ($b['bucket'] === $name) {
            return $b;
        }
    }
    throw new RuntimeException("bucket $name not found in response");
}

function earnDashOrder(User $designer, array $attrs = []): Order
{
    $client = User::factory()->client()->create();

    return Order::factory()->create(array_merge([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 100_000,
    ], $attrs));
}

function earnDashPayout(Order $order, array $attrs = []): Payout
{
    return Payout::factory()->create(array_merge([
        'designer_id' => $order->designer_id,
        'order_id' => $order->id,
        'gross_amount' => 100_000,
        'platform_fee' => 10_000,
        'net_amount' => 90_000,
        'status' => PayoutStatus::Success->value,
    ], $attrs));
}

it('returns all 5 buckets at zero and an empty feed for a designer with nothing', function () {
    $designer = User::factory()->designer()->create();

    $response = earnDashQuery($designer);
    $response->assertSuccessful();
    $response->assertJsonMissingPath('errors');

    $data = $response->json('data.designerEarningsDashboard');
    expect($data['buckets'])->toHaveCount(5)
        ->and(array_column($data['buckets'], 'bucket'))->toBe([
            'APP_PAID_OUT',
            'APP_AWAITING_PAYOUT',
            'OFFLINE_CONFIRMED',
            'OFFLINE_PENDING',
            'UNPAID',
        ])
        ->and($data['recent'])->toBe([]);

    foreach ($data['buckets'] as $bucket) {
        expect($bucket['allTime']['count'])->toBe(0)
            ->and($bucket['allTime']['netPesewas'])->toBe(0)
            ->and($bucket['thisMonth']['count'])->toBe(0)
            ->and($bucket['thisMonth']['netPesewas'])->toBe(0);
    }
});

it('splits payouts into APP_PAID_OUT vs APP_AWAITING_PAYOUT by status', function () {
    $designer = User::factory()->designer()->create();

    earnDashPayout(earnDashOrder($designer), ['net_amount' => 45_000, 'status' => PayoutStatus::Success->value]);
    earnDashPayout(earnDashOrder($designer), ['net_amount' => 30_000, 'status' => PayoutStatus::WalletPending->value]);
    earnDashPayout(earnDashOrder($designer), ['net_amount' => 10_000, 'status' => PayoutStatus::Pending->value]);
    earnDashPayout(earnDashOrder($designer), ['net_amount' => 5_000, 'status' => PayoutStatus::Failed->value]);

    $data = earnDashQuery($designer)->json('data.designerEarningsDashboard');

    $paidOut = earnDashBucket($data['buckets'], 'APP_PAID_OUT');
    $awaiting = earnDashBucket($data['buckets'], 'APP_AWAITING_PAYOUT');

    expect($paidOut['allTime']['count'])->toBe(1)
        ->and($paidOut['allTime']['netPesewas'])->toBe(45_000)
        ->and($awaiting['allTime']['count'])->toBe(3)
        ->and($awaiting['allTime']['netPesewas'])->toBe(45_000);
});

it('splits external payments into OFFLINE_CONFIRMED vs OFFLINE_PENDING by status and drops rejected ones', function () {
    $designer = User::factory()->designer()->create();

    $order = earnDashOrder($designer);
    ExternalPayment::factory()->confirmed()->create(['order_id' => $order->id, 'amount' => 25_000]);
    ExternalPayment::factory()->confirmed()->create(['order_id' => $order->id, 'amount' => 15_000]);
    ExternalPayment::factory()->create(['order_id' => $order->id, 'amount' => 12_000]); // pending by default
    ExternalPayment::factory()->rejected()->create(['order_id' => $order->id, 'amount' => 99_000]); // ignored

    $data = earnDashQuery($designer)->json('data.designerEarningsDashboard');

    $confirmed = earnDashBucket($data['buckets'], 'OFFLINE_CONFIRMED');
    $pending = earnDashBucket($data['buckets'], 'OFFLINE_PENDING');

    expect($confirmed['allTime']['count'])->toBe(2)
        ->and($confirmed['allTime']['netPesewas'])->toBe(40_000)
        ->and($pending['allTime']['count'])->toBe(1)
        ->and($pending['allTime']['netPesewas'])->toBe(12_000);
});

it('computes UNPAID as confirmed_price minus successful payments + confirmed externals, ignoring cancelled/declined/paused', function () {
    $designer = User::factory()->designer()->create();

    // (A) confirmed, no payments at all -> fully unpaid (100_000)
    earnDashOrder($designer, ['status' => 'confirmed', 'confirmed_price' => 100_000]);

    // (B) sewing, half paid via app (success) -> 60_000 remaining
    $b = earnDashOrder($designer, ['status' => 'sewing', 'confirmed_price' => 120_000]);
    Payment::factory()->success()->create(['order_id' => $b->id, 'amount' => 60_000]);

    // (C) delivered, paid via app deposit + confirmed offline balance -> fully paid (excluded)
    $c = earnDashOrder($designer, ['status' => 'delivered', 'confirmed_price' => 80_000]);
    Payment::factory()->success()->create(['order_id' => $c->id, 'amount' => 40_000]);
    ExternalPayment::factory()->confirmed()->create(['order_id' => $c->id, 'amount' => 40_000]);

    // (D) cancelled, unpaid -> excluded
    earnDashOrder($designer, ['status' => 'cancelled', 'confirmed_price' => 50_000]);

    // (E) pending (not yet confirmed) -> excluded
    earnDashOrder($designer, ['status' => 'pending', 'confirmed_price' => 75_000]);

    // (F) confirmed but no confirmed_price -> excluded
    earnDashOrder($designer, ['status' => 'confirmed', 'confirmed_price' => null]);

    $data = earnDashQuery($designer)->json('data.designerEarningsDashboard');
    $unpaid = earnDashBucket($data['buckets'], 'UNPAID');

    expect($unpaid['allTime']['count'])->toBe(2)
        ->and($unpaid['allTime']['netPesewas'])->toBe(160_000); // A=100k + B=60k
});

it('keeps thisMonth and allTime in sync when activity straddles the month boundary', function () {
    $designer = User::factory()->designer()->create();

    $orderThisMonth = earnDashOrder($designer);
    $orderLastMonth = earnDashOrder($designer);

    earnDashPayout($orderThisMonth, [
        'net_amount' => 50_000,
        'created_at' => now()->startOfMonth()->addDays(2),
    ]);
    earnDashPayout($orderLastMonth, [
        'net_amount' => 30_000,
        'created_at' => now()->subDays(40),
    ]);

    $data = earnDashQuery($designer)->json('data.designerEarningsDashboard');
    $paidOut = earnDashBucket($data['buckets'], 'APP_PAID_OUT');

    expect($paidOut['thisMonth']['count'])->toBe(1)
        ->and($paidOut['thisMonth']['netPesewas'])->toBe(50_000)
        ->and($paidOut['allTime']['count'])->toBe(2)
        ->and($paidOut['allTime']['netPesewas'])->toBe(80_000);
});

it('returns at most 5 recent items across all buckets, newest first, and tags requiresAction on pending offline', function () {
    $designer = User::factory()->designer()->create();
    // confirmed_price=null so this order itself doesn't produce an UNPAID
    // feed entry - we want to assert ordering across the other 4 sources.
    $order = earnDashOrder($designer, ['confirmed_price' => null]);

    earnDashPayout($order, ['created_at' => now()->subHours(1), 'status' => PayoutStatus::Success->value]);
    ExternalPayment::factory()->create(['order_id' => $order->id, 'created_at' => now()->subHours(2)]); // pending
    ExternalPayment::factory()->confirmed()->create(['order_id' => $order->id, 'created_at' => now()->subHours(3)]);
    earnDashPayout($order, ['created_at' => now()->subHours(4), 'status' => PayoutStatus::WalletPending->value]);
    earnDashPayout($order, ['created_at' => now()->subHours(5), 'status' => PayoutStatus::Success->value]);
    earnDashPayout($order, ['created_at' => now()->subHours(6), 'status' => PayoutStatus::Success->value]); // dropped (6th)

    $data = earnDashQuery($designer)->json('data.designerEarningsDashboard');
    expect($data['recent'])->toHaveCount(5);

    $buckets = array_column($data['recent'], 'bucket');
    expect($buckets[0])->toBe('APP_PAID_OUT')
        ->and($buckets[1])->toBe('OFFLINE_PENDING')
        ->and($buckets[2])->toBe('OFFLINE_CONFIRMED')
        ->and($buckets[3])->toBe('APP_AWAITING_PAYOUT')
        ->and($buckets[4])->toBe('APP_PAID_OUT');

    // OFFLINE_PENDING is the only row the designer can act on.
    $actionable = array_filter($data['recent'], fn (array $r) => $r['requiresAction'] === true);
    expect($actionable)->toHaveCount(1)
        ->and(array_values($actionable)[0]['bucket'])->toBe('OFFLINE_PENDING');
});

it('scopes everything to the authenticated designer and never leaks across users', function () {
    $mine = User::factory()->designer()->create();
    $theirs = User::factory()->designer()->create();

    earnDashPayout(earnDashOrder($mine), ['net_amount' => 45_000]);
    ExternalPayment::factory()->confirmed()->create([
        'order_id' => earnDashOrder($mine)->id,
        'amount' => 25_000,
    ]);

    // Other designer's stuff - must NOT appear in `mine` response.
    earnDashPayout(earnDashOrder($theirs), ['net_amount' => 99_999]);
    ExternalPayment::factory()->confirmed()->create([
        'order_id' => earnDashOrder($theirs)->id,
        'amount' => 88_888,
    ]);

    $data = earnDashQuery($mine)->json('data.designerEarningsDashboard');
    $paidOut = earnDashBucket($data['buckets'], 'APP_PAID_OUT');
    $offlineConfirmed = earnDashBucket($data['buckets'], 'OFFLINE_CONFIRMED');

    expect($paidOut['allTime']['netPesewas'])->toBe(45_000)
        ->and($offlineConfirmed['allTime']['netPesewas'])->toBe(25_000)
        ->and(count($data['recent']))->toBeLessThanOrEqual(5);

    foreach ($data['recent'] as $row) {
        expect($row['netPesewas'])->not->toBe(99_999)
            ->and($row['netPesewas'])->not->toBe(88_888);
    }
});

it('rejects unauthenticated callers', function () {
    $response = test()->postJson('/graphql', [
        'query' => '{ designerEarningsDashboard { buckets { bucket allTime { netPesewas } } } }',
    ]);

    expect($response->json('errors.0.message'))->toBe('Unauthenticated.');
});
