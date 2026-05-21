<?php

declare(strict_types=1);

use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('reviews.reminder_delay_hours', 24);
    config()->set('reviews.reminder_interval_hours', 72);
    config()->set('reviews.reminder_max_attempts', 3);
    config()->set('reviews.submission_window_days', 30);
});

/**
 * Build a delivered order whose delivered_at sits $hoursAgo in the past.
 */
function deliveredOrder(int $hoursAgo): Order
{
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered->value,
        'delivered_at' => now()->subHours($hoursAgo),
    ]);
}

it('reminds a client whose order is delivered + past the delay grace + unreviewed', function () {
    $order = deliveredOrder(hoursAgo: 25);

    $this->artisan('reviews:remind-unreviewed')
        ->expectsOutputToContain('Reminded 1 order(s).')
        ->assertSuccessful();

    expect(Notification::query()
        ->where('user_id', $order->client_id)
        ->where('type', NotificationType::ReviewReminder->value)
        ->count())->toBe(1);
});

it('skips orders inside the delay grace window', function () {
    $order = deliveredOrder(hoursAgo: 6);

    $this->artisan('reviews:remind-unreviewed')
        ->expectsOutputToContain('No orders due')
        ->assertSuccessful();

    expect(Notification::query()
        ->where('user_id', $order->client_id)->count())->toBe(0);
});

it('skips orders that already have a review', function () {
    $order = deliveredOrder(hoursAgo: 50);
    Review::factory()->create([
        'order_id' => $order->id,
        'reviewer_id' => $order->client_id,
        'designer_id' => $order->designer_id,
        'rating' => 5,
    ]);

    $this->artisan('reviews:remind-unreviewed')
        ->expectsOutputToContain('No orders due')
        ->assertSuccessful();

    expect(Notification::query()->count())->toBe(0);
});

it('skips orders older than the submission window', function () {
    $order = deliveredOrder(hoursAgo: 24 * 31);

    $this->artisan('reviews:remind-unreviewed')
        ->expectsOutputToContain('No orders due')
        ->assertSuccessful();

    expect(Notification::query()->count())->toBe(0);
});

it('respects the interval between repeated reminders', function () {
    $order = deliveredOrder(hoursAgo: 50);
    Notification::factory()->create([
        'user_id' => $order->client_id,
        'type' => NotificationType::ReviewReminder->value,
        'title' => 'How was your order?',
        'body' => 'Test',
        'data' => ['order_id' => $order->id],
        'created_at' => now()->subHours(10),
    ]);

    $this->artisan('reviews:remind-unreviewed')
        ->expectsOutputToContain('No orders due')
        ->assertSuccessful();

    // Still only the one we seeded, no fresh send.
    expect(Notification::query()->count())->toBe(1);
});

it('sends the next reminder once the interval has elapsed', function () {
    $order = deliveredOrder(hoursAgo: 24 * 5);
    Notification::factory()->create([
        'user_id' => $order->client_id,
        'type' => NotificationType::ReviewReminder->value,
        'title' => 'How was your order?',
        'body' => 'Test',
        'data' => ['order_id' => $order->id],
        'created_at' => now()->subHours(73),
    ]);

    $this->artisan('reviews:remind-unreviewed')
        ->expectsOutputToContain('Reminded 1 order(s).')
        ->assertSuccessful();

    expect(Notification::query()
        ->where('type', NotificationType::ReviewReminder->value)
        ->count())->toBe(2);
});

it('stops sending after the max-attempts cap', function () {
    $order = deliveredOrder(hoursAgo: 24 * 10);
    foreach ([300, 200, 100] as $hoursAgo) {
        Notification::factory()->create([
            'user_id' => $order->client_id,
            'type' => NotificationType::ReviewReminder->value,
            'title' => 'How was your order?',
            'body' => 'Test',
            'data' => ['order_id' => $order->id],
            'created_at' => now()->subHours($hoursAgo),
        ]);
    }

    $this->artisan('reviews:remind-unreviewed')
        ->expectsOutputToContain('No orders due')
        ->assertSuccessful();

    expect(Notification::query()
        ->where('type', NotificationType::ReviewReminder->value)
        ->count())->toBe(3);
});

it('reports without sending when --dry-run is set', function () {
    $order = deliveredOrder(hoursAgo: 25);

    $this->artisan('reviews:remind-unreviewed --dry-run')
        ->expectsOutputToContain('[dry-run] Would remind 1 order')
        ->assertSuccessful();

    expect(Notification::query()->count())->toBe(0);
    expect($order->fresh())->not->toBeNull();
});

it('still creates the in-app notification when the user has push muted', function () {
    $order = deliveredOrder(hoursAgo: 25);
    // Mute every channel for ReviewReminder; the DB feed row must
    // still appear because NotificationService.send always persists.
    $order->client->update([
        'notification_preferences' => [
            NotificationType::ReviewReminder->value => [
                'push' => false,
                'email' => false,
                'sms' => false,
            ],
        ],
    ]);

    $this->artisan('reviews:remind-unreviewed')->assertSuccessful();

    expect(Notification::query()
        ->where('user_id', $order->client_id)
        ->where('type', NotificationType::ReviewReminder->value)
        ->count())->toBe(1);
});
