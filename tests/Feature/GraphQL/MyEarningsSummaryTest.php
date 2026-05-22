<?php

declare(strict_types=1);

use App\Enums\PayoutStatus;
use App\Models\Order;
use App\Models\Payout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function postEarnings(User $designer, ?string $from = null, ?string $to = null): \Illuminate\Testing\TestResponse
{
    $variables = array_filter([
        'from' => $from,
        'to' => $to,
    ], fn ($v) => $v !== null);

    return test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => 'query MyEarnings($from: DateTime, $to: DateTime) {
            myEarningsSummary(from: $from, to: $to) {
                ordersCount
                grossPesewas
                feePesewas
                netPesewas
                paidOutPesewas
                awaitingPayoutSetupPesewas
                breakdown {
                    payoutId
                    orderId
                    grossPesewas
                    feePesewas
                    netPesewas
                    status
                    transferredAt
                    createdAt
                }
            }
        }',
        'variables' => $variables ?: null,
    ]);
}

it('returns zeros for a designer with no payouts in the window', function () {
    $designer = User::factory()->designer()->create();

    $response = postEarnings($designer);
    $response->assertSuccessful();

    expect($response->json('data.myEarningsSummary'))->toMatchArray([
        'ordersCount' => 0,
        'grossPesewas' => 0,
        'feePesewas' => 0,
        'netPesewas' => 0,
        'paidOutPesewas' => 0,
        'awaitingPayoutSetupPesewas' => 0,
        'breakdown' => [],
    ]);
});

it('aggregates totals, splits paid-out vs awaiting-payout-setup, and lists every payout', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $orderA = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);
    $orderB = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);

    Payout::factory()->create([
        'designer_id' => $designer->id,
        'order_id' => $orderA->id,
        'gross_amount' => 50_000,
        'platform_fee' => 5_000,
        'net_amount' => 45_000,
        'status' => PayoutStatus::Success,
        'transferred_at' => now(),
    ]);
    Payout::factory()->create([
        'designer_id' => $designer->id,
        'order_id' => $orderB->id,
        'gross_amount' => 30_000,
        'platform_fee' => 3_000,
        'net_amount' => 27_000,
        'status' => PayoutStatus::WalletPending,
        'transferred_at' => null,
    ]);

    $response = postEarnings($designer);
    $response->assertSuccessful();

    $summary = $response->json('data.myEarningsSummary');
    expect($summary['ordersCount'])->toBe(2);
    expect($summary['grossPesewas'])->toBe(80_000);
    expect($summary['feePesewas'])->toBe(8_000);
    expect($summary['netPesewas'])->toBe(72_000);
    expect($summary['paidOutPesewas'])->toBe(45_000);
    expect($summary['awaitingPayoutSetupPesewas'])->toBe(27_000);
    expect($summary['breakdown'])->toHaveCount(2);
});

it('scopes strictly to the authenticated designer', function () {
    $me = User::factory()->designer()->create();
    $other = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $otherOrder = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $other->id,
    ]);

    Payout::factory()->create([
        'designer_id' => $other->id,
        'order_id' => $otherOrder->id,
        'gross_amount' => 99_999,
        'net_amount' => 90_000,
        'status' => PayoutStatus::Success,
    ]);

    $response = postEarnings($me);
    $response->assertSuccessful();
    expect($response->json('data.myEarningsSummary.grossPesewas'))->toBe(0);
    expect($response->json('data.myEarningsSummary.breakdown'))->toBe([]);
});

it('respects the from/to window - drops payouts outside it', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);

    $inWindow = Payout::factory()->create([
        'designer_id' => $designer->id,
        'order_id' => $order->id,
        'gross_amount' => 10_000,
        'net_amount' => 9_000,
        'status' => PayoutStatus::Success,
        'created_at' => now()->subDays(5),
    ]);
    $oldOrder = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);
    Payout::factory()->create([
        'designer_id' => $designer->id,
        'order_id' => $oldOrder->id,
        'gross_amount' => 20_000,
        'net_amount' => 18_000,
        'status' => PayoutStatus::Success,
        'created_at' => now()->subYear(),
    ]);

    // Lighthouse's DateTime scalar parses 'Y-m-d H:i:s' (no T, no offset).
    $response = postEarnings(
        $designer,
        from: now()->subDays(10)->format('Y-m-d H:i:s'),
        to: now()->format('Y-m-d H:i:s'),
    );
    $response->assertSuccessful();
    expect($response->json('data.myEarningsSummary.ordersCount'))->toBe(1);
    expect($response->json('data.myEarningsSummary.grossPesewas'))->toBe(10_000);
    expect($response->json('data.myEarningsSummary.breakdown.0.payoutId'))->toBe($inWindow->id);
});

it('counts distinct orders, not payouts, when one order has multiple payout rows', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);

    // Two rows for the SAME order (e.g. a retry replaced a failed one).
    Payout::factory()->count(2)->create([
        'designer_id' => $designer->id,
        'order_id' => $order->id,
        'gross_amount' => 10_000,
        'platform_fee' => 1_000,
        'net_amount' => 9_000,
        'status' => PayoutStatus::Success,
    ]);

    $response = postEarnings($designer);
    $response->assertSuccessful();
    expect($response->json('data.myEarningsSummary.ordersCount'))->toBe(1);
    expect($response->json('data.myEarningsSummary.breakdown'))->toHaveCount(2);
});

it('refuses to answer without auth', function () {
    $response = test()->postJson('/graphql', [
        'query' => 'query { myEarningsSummary { grossPesewas } }',
    ]);

    $response->assertSuccessful();
    expect($response->json('data.myEarningsSummary'))->toBeNull();
    expect($response->json('errors.0.message'))->toBe('Unauthenticated.');
});

// ── Slice 4: offline payments fold into the same report ────────────

it('includes confirmed offline payments in gross + net + offlineGross', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = \App\Models\Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    // App-routed payout: gross 10_000, fee 1_000, net 9_000.
    \App\Models\Payout::factory()->create([
        'designer_id' => $designer->id,
        'order_id' => $order->id,
        'gross_amount' => 10_000,
        'platform_fee' => 1_000,
        'net_amount' => 9_000,
        'status' => PayoutStatus::Success,
    ]);

    // Confirmed offline: 5_000 (no fee).
    \App\Models\ExternalPayment::factory()->confirmed()->create([
        'order_id' => $order->id,
        'amount' => 5_000,
    ]);

    // Pending offline: must NOT count toward gross/net.
    \App\Models\ExternalPayment::factory()->create([
        'order_id' => $order->id,
        'amount' => 99_000,
    ]);

    $response = test()
        ->actingAs($designer, 'sanctum')
        ->postJson('/graphql', [
            'query' => '
                query {
                    myEarningsSummary(
                        from: "2000-01-01 00:00:00"
                        to: "2099-12-31 23:59:59"
                    ) {
                        grossPesewas
                        netPesewas
                        feePesewas
                        offlineGrossPesewas
                        offlineCount
                        ordersCount
                        breakdown { source payoutId grossPesewas netPesewas }
                    }
                }
            ',
        ]);

    $data = $response->json('data.myEarningsSummary');
    expect($data['grossPesewas'])->toBe(15_000)
        ->and($data['netPesewas'])->toBe(14_000)
        ->and($data['feePesewas'])->toBe(1_000)
        ->and($data['offlineGrossPesewas'])->toBe(5_000)
        ->and($data['offlineCount'])->toBe(1)
        ->and($data['ordersCount'])->toBe(1);

    $sources = array_column($data['breakdown'], 'source');
    expect($sources)->toContain('app')->toContain('offline');
});

it('returns zero offlineGrossPesewas when only payouts are present', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = \App\Models\Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    \App\Models\Payout::factory()->create([
        'designer_id' => $designer->id,
        'order_id' => $order->id,
        'gross_amount' => 20_000,
        'platform_fee' => 2_000,
        'net_amount' => 18_000,
        'status' => PayoutStatus::Success,
    ]);

    $response = test()
        ->actingAs($designer, 'sanctum')
        ->postJson('/graphql', [
            'query' => '
                query {
                    myEarningsSummary(
                        from: "2000-01-01 00:00:00"
                        to: "2099-12-31 23:59:59"
                    ) {
                        grossPesewas offlineGrossPesewas offlineCount
                    }
                }
            ',
        ]);

    $data = $response->json('data.myEarningsSummary');
    expect($data['grossPesewas'])->toBe(20_000)
        ->and($data['offlineGrossPesewas'])->toBe(0)
        ->and($data['offlineCount'])->toBe(0);
});
