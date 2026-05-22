<?php

declare(strict_types=1);

use App\Enums\PaymentScheduleStage;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentScheduleItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * BE-NIDLO-PAY-SCHED-01 - designer-defined payment schedule mutation.
 *
 * Replaces the hardcoded 50/50 deposit/balance split with per-stage
 * installments. The mutation's invariants matter as much as the math
 * does, so each is locked here: ownership, price-required, lock-on-
 * payment, percent/amount XOR, stage uniqueness, sum-equals-price.
 */
function schedQuery(User $actor, string $orderId, array $items): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($actor, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation SetPaymentSchedule($input: SetPaymentScheduleInput!) {
                setPaymentSchedule(input: $input) {
                    id
                    paymentSchedule {
                        stage
                        stageLabel
                        percentX100
                        amountPesewas
                        position
                    }
                    paymentSummary {
                        depositAmount
                        balanceAmount
                    }
                }
            }
        ',
        'variables' => ['input' => ['orderId' => $orderId, 'items' => $items]],
    ]);
}

function schedOrder(User $designer, array $attrs = []): Order
{
    $client = User::factory()->client()->create();

    return Order::factory()->create(array_merge([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'pending',
        'confirmed_price' => 100_000,
    ], $attrs));
}

it('rejects non-designer callers', function () {
    $designer = User::factory()->designer()->create();
    $stranger = User::factory()->designer()->create();
    $order = schedOrder($designer);

    $response = schedQuery($stranger, $order->id, [
        ['stage' => 'at_confirmation', 'percentX100' => 10_000],
    ]);

    expect($response->json('errors.0.extensions.validation.orderId.0'))
        ->toContain('Only the designer');
});

it('refuses to set a schedule when no confirmed_price is on the order', function () {
    $designer = User::factory()->designer()->create();
    $order = schedOrder($designer, ['confirmed_price' => null]);

    $response = schedQuery($designer, $order->id, [
        ['stage' => 'at_confirmation', 'percentX100' => 10_000],
    ]);

    expect($response->json('errors.0.extensions.validation.orderId.0'))
        ->toContain('confirmed price');
});

it('locks the schedule once a successful Payment exists on the order', function () {
    $designer = User::factory()->designer()->create();
    $order = schedOrder($designer);

    Payment::factory()->success()->create(['order_id' => $order->id]);

    $response = schedQuery($designer, $order->id, [
        ['stage' => 'at_confirmation', 'percentX100' => 10_000],
    ]);

    expect($response->json('errors.0.extensions.validation.orderId.0'))
        ->toContain('locked once a payment');
});

it('rejects a row that supplies both percent and amount, or neither', function () {
    $designer = User::factory()->designer()->create();
    $order = schedOrder($designer);

    $both = schedQuery($designer, $order->id, [
        ['stage' => 'at_confirmation', 'percentX100' => 5_000, 'amountPesewas' => 50_000],
    ]);
    $bothValidation = $both->json('errors.0.extensions.validation');
    expect($bothValidation['items.0'][0])->toContain('exactly one');

    $neither = schedQuery($designer, $order->id, [
        ['stage' => 'at_confirmation'],
    ]);
    $neitherValidation = $neither->json('errors.0.extensions.validation');
    expect($neitherValidation['items.0'][0])->toContain('exactly one');
});

it('rejects duplicate stages within the same schedule', function () {
    $designer = User::factory()->designer()->create();
    $order = schedOrder($designer);

    $response = schedQuery($designer, $order->id, [
        ['stage' => 'at_confirmation', 'percentX100' => 5_000],
        ['stage' => 'at_confirmation', 'percentX100' => 5_000],
    ]);

    $validation = $response->json('errors.0.extensions.validation');
    expect($validation['items.1.stage'][0])->toContain('one installment per stage');
});

it('rejects an unknown stage value', function () {
    $designer = User::factory()->designer()->create();
    $order = schedOrder($designer);

    $response = schedQuery($designer, $order->id, [
        ['stage' => 'at_pickup', 'percentX100' => 10_000],
    ]);

    $validation = $response->json('errors.0.extensions.validation');
    expect($validation['items.0.stage'][0])->toContain('Unknown stage');
});

it('rejects schedules whose resolved total does not equal confirmed_price', function () {
    $designer = User::factory()->designer()->create();
    $order = schedOrder($designer, ['confirmed_price' => 100_000]);

    // 50% + 30% = 80% of 100_000 = 80_000 != 100_000.
    $response = schedQuery($designer, $order->id, [
        ['stage' => 'at_confirmation', 'percentX100' => 5_000],
        ['stage' => 'at_delivered', 'percentX100' => 3_000],
    ]);

    expect($response->json('errors.0.extensions.validation.items.0'))
        ->toContain('add up to the order price');
});

it('persists a mixed percent + amount schedule that sums to the price', function () {
    $designer = User::factory()->designer()->create();
    $order = schedOrder($designer, ['confirmed_price' => 200_000]);

    // 50% deposit (100_000) + 60_000 at fabric_ready + 40_000 on delivery
    $response = schedQuery($designer, $order->id, [
        ['stage' => 'at_confirmation', 'percentX100' => 5_000],
        ['stage' => 'at_fabric_ready', 'amountPesewas' => 60_000],
        ['stage' => 'at_delivered', 'amountPesewas' => 40_000],
    ]);

    $response->assertSuccessful();
    $response->assertJsonMissingPath('errors');

    expect(PaymentScheduleItem::where('order_id', $order->id)->count())->toBe(3);
});

it('replaces an existing schedule when re-set (does not append)', function () {
    $designer = User::factory()->designer()->create();
    $order = schedOrder($designer, ['confirmed_price' => 100_000]);

    schedQuery($designer, $order->id, [
        ['stage' => 'at_confirmation', 'percentX100' => 10_000],
    ])->assertSuccessful();
    expect(PaymentScheduleItem::where('order_id', $order->id)->count())->toBe(1);

    schedQuery($designer, $order->id, [
        ['stage' => 'at_confirmation', 'percentX100' => 5_000],
        ['stage' => 'at_delivered', 'percentX100' => 5_000],
    ])->assertSuccessful();

    $items = PaymentScheduleItem::where('order_id', $order->id)->get();
    expect($items->count())->toBe(2)
        ->and($items->pluck('stage')->map(fn ($s) => $s->value)->sort()->values()->all())
        ->toBe(['at_confirmation', 'at_delivered']);
});

it('accepts an empty schedule to fall back to the legacy 50/50 split', function () {
    $designer = User::factory()->designer()->create();
    $order = schedOrder($designer, ['confirmed_price' => 100_000]);

    PaymentScheduleItem::factory()->percent(5_000, PaymentScheduleStage::AtConfirmation)
        ->create(['order_id' => $order->id]);
    expect(PaymentScheduleItem::where('order_id', $order->id)->count())->toBe(1);

    $response = schedQuery($designer, $order->id, []);
    $response->assertSuccessful();

    expect(PaymentScheduleItem::where('order_id', $order->id)->count())->toBe(0)
        ->and($response->json('data.setPaymentSchedule.paymentSummary.depositAmount'))->toBe(50_000)
        ->and($response->json('data.setPaymentSchedule.paymentSummary.balanceAmount'))->toBe(50_000);
});

it('makes paymentSummary derive deposit/balance from the schedule when one exists', function () {
    $designer = User::factory()->designer()->create();
    $order = schedOrder($designer, ['confirmed_price' => 100_000]);

    // 30% at confirmation -> deposit_amount = 30_000; balance = 70_000.
    schedQuery($designer, $order->id, [
        ['stage' => 'at_confirmation', 'percentX100' => 3_000],
        ['stage' => 'at_fabric_ready', 'percentX100' => 3_000],
        ['stage' => 'at_delivered', 'percentX100' => 4_000],
    ])->assertSuccessful();

    $order->refresh()->load(['payments', 'externalPayments', 'paymentScheduleItems']);
    $summary = $order->payment_summary;

    expect($summary['deposit_amount'])->toBe(30_000)
        ->and($summary['balance_amount'])->toBe(70_000);
});

it('rejects unauthenticated callers', function () {
    $designer = User::factory()->designer()->create();
    $order = schedOrder($designer);

    $response = test()->postJson('/graphql', [
        'query' => 'mutation { setPaymentSchedule(input: {orderId: "'.$order->id.'", items: []}) { id } }',
    ]);

    expect($response->json('errors.0.message'))->toBe('Unauthenticated.');
});
