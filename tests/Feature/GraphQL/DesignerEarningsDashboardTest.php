<?php

declare(strict_types=1);

use App\Enums\PayoutStatus;
use App\Models\Order;
use App\Models\Payout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * BE-NIDLO-EARN-DASH-01 - the dashboard earnings panel.
 *
 * One round-trip returning {thisMonth, last30Days, allTime, recent}
 * so the FE dashboard never needs three parallel myEarningsSummary
 * calls + a separate transaction list query. Window membership keys
 * off payouts.created_at (same rule MyEarningsSummary uses) so
 * wallet_pending rows still surface in the window they were earned.
 */
function dashboardQuery(User $actor): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($actor, 'sanctum')->postJson('/graphql', [
        'query' => '
            query DesignerEarningsDashboard {
                designerEarningsDashboard {
                    thisMonth { ordersCount netPesewas paidOutPesewas awaitingPayoutSetupPesewas }
                    last30Days { ordersCount netPesewas }
                    allTime { ordersCount netPesewas grossPesewas feePesewas }
                    recent {
                        payoutId orderId netPesewas status createdAt
                    }
                }
            }
        ',
    ]);
}

function makePayout(User $designer, array $attrs = []): Payout
{
    $client = User::factory()->client()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    return Payout::factory()->create(array_merge([
        'designer_id' => $designer->id,
        'order_id' => $order->id,
        'gross_amount' => 50_000,
        'platform_fee' => 5_000,
        'net_amount' => 45_000,
        'status' => PayoutStatus::Success->value,
    ], $attrs));
}

it('returns zero summaries and empty recent for a designer with no payouts', function () {
    $designer = User::factory()->designer()->create();

    $response = dashboardQuery($designer);

    $response->assertSuccessful();
    $response->assertJsonMissingPath('errors');

    $data = $response->json('data.designerEarningsDashboard');
    expect($data['thisMonth']['ordersCount'])->toBe(0)
        ->and($data['thisMonth']['netPesewas'])->toBe(0)
        ->and($data['last30Days']['ordersCount'])->toBe(0)
        ->and($data['allTime']['ordersCount'])->toBe(0)
        ->and($data['recent'])->toBe([]);
});

it('sums each window correctly when payouts span multiple time buckets', function () {
    $designer = User::factory()->designer()->create();

    // 2 payouts inside this month -> in thisMonth + last30Days + allTime
    makePayout($designer, ['net_amount' => 45_000, 'created_at' => now()->startOfMonth()->addDays(2)]);
    makePayout($designer, ['net_amount' => 45_000, 'created_at' => now()->startOfMonth()->addDays(5)]);
    // 1 payout 20 days ago - in last30Days + allTime, NOT in thisMonth if startOfMonth > 20 days ago.
    // Use 40 days ago instead so it lands outside both last30Days AND thisMonth, only in allTime.
    makePayout($designer, ['net_amount' => 20_000, 'created_at' => now()->subDays(40)]);

    $response = dashboardQuery($designer);
    $data = $response->json('data.designerEarningsDashboard');

    expect($data['thisMonth']['ordersCount'])->toBe(2)
        ->and($data['thisMonth']['netPesewas'])->toBe(90_000)
        ->and($data['last30Days']['ordersCount'])->toBe(2)
        ->and($data['last30Days']['netPesewas'])->toBe(90_000)
        ->and($data['allTime']['ordersCount'])->toBe(3)
        ->and($data['allTime']['netPesewas'])->toBe(110_000)
        ->and($data['allTime']['grossPesewas'])->toBe(150_000)
        ->and($data['allTime']['feePesewas'])->toBe(15_000);
});

it('splits net into paidOut vs awaiting-payout-setup by status', function () {
    $designer = User::factory()->designer()->create();
    makePayout($designer, ['net_amount' => 45_000, 'status' => PayoutStatus::Success->value]);
    makePayout($designer, ['net_amount' => 30_000, 'status' => PayoutStatus::WalletPending->value]);
    makePayout($designer, ['net_amount' => 10_000, 'status' => PayoutStatus::Pending->value]);

    $data = dashboardQuery($designer)->json('data.designerEarningsDashboard');

    expect($data['thisMonth']['paidOutPesewas'])->toBe(45_000)
        ->and($data['thisMonth']['awaitingPayoutSetupPesewas'])->toBe(30_000)
        ->and($data['thisMonth']['netPesewas'])->toBe(85_000);
});

it('returns at most 5 most-recent payouts, newest first', function () {
    $designer = User::factory()->designer()->create();
    for ($i = 0; $i < 8; $i++) {
        makePayout($designer, ['created_at' => now()->subHours($i + 1)]);
    }

    $data = dashboardQuery($designer)->json('data.designerEarningsDashboard');

    expect($data['recent'])->toHaveCount(5);
    // Newest first - the first item's createdAt > the last item's createdAt.
    $first = $data['recent'][0]['createdAt'];
    $last = $data['recent'][4]['createdAt'];
    expect(strcmp($first, $last))->toBeGreaterThan(0);
});

it('scopes payouts to the authenticated designer and never leaks across users', function () {
    $mine = User::factory()->designer()->create();
    $theirs = User::factory()->designer()->create();

    makePayout($mine, ['net_amount' => 45_000]);
    makePayout($theirs, ['net_amount' => 99_999]);

    $data = dashboardQuery($mine)->json('data.designerEarningsDashboard');

    expect($data['allTime']['ordersCount'])->toBe(1)
        ->and($data['allTime']['netPesewas'])->toBe(45_000)
        ->and($data['recent'])->toHaveCount(1);
});

it('rejects unauthenticated callers', function () {
    $response = test()->postJson('/graphql', [
        'query' => '{ designerEarningsDashboard { allTime { netPesewas } } }',
    ]);

    expect($response->json('errors.0.message'))->toBe('Unauthenticated.');
});
