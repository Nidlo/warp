<?php

declare(strict_types=1);

use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Events\PaymentStatusChanged;
use App\Jobs\ProcessPayoutJob;
use App\Listeners\ProcessInstantPayout;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

/**
 * Listener now dispatches a queued ProcessPayoutJob instead of
 * running the payout synchronously. These tests pin the status-guard
 * branch so a non-Success event never queues a job; the full retry +
 * ledger semantics live in ProcessPayoutJobTest + PayoutServiceTest.
 */
function makeSuccessfulPayment(): Payment
{
    $designer = User::factory()->create(['phone' => '+233241234567']);
    $client = User::factory()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'confirmed_price' => 50000,
    ]);

    return Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Success,
        'provider' => PaymentProvider::Moolre,
    ]);
}

beforeEach(function () {
    Bus::fake();
});

it('dispatches ProcessPayoutJob when payment is Success', function () {
    $payment = makeSuccessfulPayment();

    (new ProcessInstantPayout)->handle(new PaymentStatusChanged($payment));

    Bus::assertDispatched(ProcessPayoutJob::class, fn ($job) => $job->paymentId === $payment->id);
});

it('does NOT dispatch when payment status is Pending', function () {
    $payment = makeSuccessfulPayment();
    $payment->status = PaymentStatus::Pending;

    (new ProcessInstantPayout)->handle(new PaymentStatusChanged($payment));

    Bus::assertNotDispatched(ProcessPayoutJob::class);
});

it('does NOT dispatch when payment status is Failed', function () {
    $payment = makeSuccessfulPayment();
    $payment->status = PaymentStatus::Failed;

    (new ProcessInstantPayout)->handle(new PaymentStatusChanged($payment));

    Bus::assertNotDispatched(ProcessPayoutJob::class);
});

it('does NOT dispatch when payment status is Refunded', function () {
    $payment = makeSuccessfulPayment();
    $payment->status = PaymentStatus::Refunded;

    (new ProcessInstantPayout)->handle(new PaymentStatusChanged($payment));

    Bus::assertNotDispatched(ProcessPayoutJob::class);
});
