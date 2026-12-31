<?php

declare(strict_types=1);

use App\Enums\OrderOfferState;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\DesignerProfile;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Order\OrderOfferService;
use App\Services\Order\OrderService;
use App\Services\Payment\PaymentService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->freezeSecond();
    $this->client = User::factory()->client()->create();
    $this->designer = User::factory()->designer()->create(['first_name' => 'Ama', 'last_name' => 'Owusu']);
    DesignerProfile::factory()->create(['user_id' => $this->designer->id]);
    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->designer->id,
        'budget_max' => 50_000,
    ]);
});

function runUnansweredSweep(): void
{
    test()->artisan('orders:decline-unanswered')->assertSuccessful();
}

/** @return list<string> */
function unansweredNotices(User $user): array
{
    return Notification::query()->where('user_id', $user->id)->pluck('body')->all();
}

function paidWhilePending(Order $order): Payment
{
    return Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 25_000,
    ]);
}

it('declines an order once the designer has missed the window, and tells both sides', function () {
    $this->travel(24 * 60 - 1)->minutes();
    runUnansweredSweep();
    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending);

    $this->travel(1)->minutes();
    runUnansweredSweep();

    $order = $this->order->fresh();
    $update = $order->updates()->sole();
    $reference = $order->displayReference();
    expect($order->status)->toBe(OrderStatus::Declined)
        ->and($order->decline_reason)->toBe('No response within 24 hours.')
        ->and($update->to_status)->toBe(OrderStatus::Declined)
        ->and($update->updated_by)->toBeNull()
        ->and($update->notes)->toBe('No response within 24 hours.')
        ->and(unansweredNotices($this->client))->toBe([
            "Ama Owusu didn't respond to order {$reference} in time, so it was declined. You can order from another designer.",
        ])
        ->and(unansweredNotices($this->designer))->toBe([
            "Order {$reference} was declined because you didn't respond in time.",
        ]);

    runUnansweredSweep();
    expect($order->updates()->count())->toBe(1)
        ->and(unansweredNotices($this->client))->toHaveCount(1);
});

it('refunds what was paid and says so', function () {
    $payment = paidWhilePending($this->order);
    $gateway = Mockery::mock(PaymentService::class);
    $gateway->shouldReceive('initiateRefund')->once()->andReturnUsing(function (Payment $payment): Payment {
        $payment->update(['status' => PaymentStatus::Refunded]);

        return $payment;
    });
    app()->instance(PaymentService::class, $gateway);

    $this->travel(25)->hours();
    runUnansweredSweep();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and(unansweredNotices($this->client)[0])->toContain('Your payment is being refunded.');
});

it('stays declined when the refund fails, without promising one', function () {
    paidWhilePending($this->order);
    $gateway = Mockery::mock(PaymentService::class);
    $gateway->shouldReceive('initiateRefund')->once()->andThrow(new RuntimeException('gateway down'));
    app()->instance(PaymentService::class, $gateway);

    $this->travel(25)->hours();
    runUnansweredSweep();

    expect($this->order->fresh()->status)->toBe(OrderStatus::Declined)
        ->and(unansweredNotices($this->client)[0])->not->toContain('refunded');
});

it("counts the designer's offer as an answer, even after the client counters", function () {
    $offers = app(OrderOfferService::class);
    $offers->proposePrice($this->order, $this->designer, 60_000);
    $offers->proposePrice($this->order, $this->client, 45_000);

    $this->travel(3)->days();
    runUnansweredSweep();

    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending);
});

it('declines when only the client made an offer, and closes that offer', function () {
    app(OrderOfferService::class)->proposePrice($this->order, $this->client, 45_000);

    $this->travel(25)->hours();
    runUnansweredSweep();

    expect($this->order->fresh()->status)->toBe(OrderStatus::Declined)
        ->and($this->order->offers()->sole()->state)->toBe(OrderOfferState::Closed);
});

it('leaves orders that are not pending alone', function (OrderStatus $status) {
    $this->order->update(['status' => $status]);

    $this->travel(25)->hours();
    runUnansweredSweep();

    expect($this->order->fresh()->status)->toBe($status)
        ->and($this->order->updates()->count())->toBe(0);
})->with(array_values(array_filter(OrderStatus::cases(), fn (OrderStatus $status) => $status !== OrderStatus::Pending)));

it('gives an order from before the limit one notice and a full window', function () {
    $this->order->update(['respond_by' => null, 'created_at' => now()->subMonth()]);

    runUnansweredSweep();
    runUnansweredSweep();

    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($this->order->fresh()->respond_by->equalTo(now()->addDay()))->toBeTrue()
        ->and(unansweredNotices($this->designer))->toBe([
            "Respond to order {$this->order->displayReference()} within 24 hours, or it will be declined.",
        ])
        ->and(unansweredNotices($this->client))->toBe([]);

    $this->travel(24)->hours();
    runUnansweredSweep();
    expect($this->order->fresh()->status)->toBe(OrderStatus::Declined);
});

it('leaves an order alone when the designer answers just before it is declined', function () {
    $this->travel(25)->hours();
    $stale = Order::query()->findOrFail($this->order->id);
    app(OrderOfferService::class)->respondToOrder($this->order, $this->designer, 'accept', acceptedPrice: 40_000);

    expect(app(OrderService::class)->declineUnanswered($stale))->toBeFalse()
        ->and($this->order->fresh()->status)->toBe(OrderStatus::Confirmed);
});

it('carries on when one order fails', function () {
    $other = Order::factory()->create(['client_id' => $this->client->id, 'designer_id' => $this->designer->id]);
    $failingId = $this->order->id;
    Order::updating(function (Order $order) use ($failingId): void {
        if ($order->id === $failingId) {
            throw new RuntimeException('cannot save');
        }
    });

    $this->travel(25)->hours();
    runUnansweredSweep();

    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($other->fresh()->status)->toBe(OrderStatus::Declined);
});

it('runs every five minutes', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'orders:decline-unanswered'));

    expect($event?->expression)->toBe('*/5 * * * *');
});
