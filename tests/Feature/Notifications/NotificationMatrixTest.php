<?php

declare(strict_types=1);

use App\Enums\NotificationCategory;
use App\Enums\NotificationType;
use App\Models\ContactChannel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('files every notification type under a category', function () {
    foreach (NotificationType::cases() as $type) {
        expect($type->category())->toBeInstanceOf(NotificationCategory::class);
    }
});

it('applies the category defaults to a new user', function () {
    $user = User::factory()->create(['notification_preferences' => null]);

    expect($user->wantsChannel(NotificationCategory::Orders, 'push'))->toBeTrue()
        ->and($user->wantsChannel(NotificationCategory::Orders, 'email'))->toBeTrue()
        ->and($user->wantsChannel(NotificationCategory::Orders, 'sms'))->toBeFalse()
        ->and($user->wantsChannel(NotificationCategory::Payments, 'sms'))->toBeTrue()
        ->and($user->wantsChannel(NotificationCategory::Messages, 'email'))->toBeFalse();
});

it('keeps marketing off on every channel until the user opts in', function () {
    $user = User::factory()->create(['notification_preferences' => null]);
    ContactChannel::factory()->for($user)->create(['is_primary' => true]);

    foreach (array_diff(NotificationCategory::CHANNELS, ['in_app']) as $channel) {
        expect($user->wantsChannel(NotificationCategory::Marketing, $channel))->toBeFalse();
    }
});

it('always keeps in-app on', function () {
    $user = User::factory()->create(['notification_preferences' => ['orders' => ['in_app' => false]]]);

    expect($user->wantsChannel(NotificationCategory::Orders, 'in_app'))->toBeTrue();
});

it('sends order and payment updates to the primary connected chat app by default', function () {
    $user = User::factory()->create(['notification_preferences' => null]);
    ContactChannel::factory()->for($user)->create(['is_primary' => false]);
    ContactChannel::factory()->whatsapp()->for($user)->create(['is_primary' => true]);

    expect($user->wantsChannel(NotificationCategory::Orders, 'whatsapp'))->toBeTrue()
        ->and($user->wantsChannel(NotificationCategory::Payments, 'whatsapp'))->toBeTrue()
        ->and($user->wantsChannel(NotificationCategory::Orders, 'telegram'))->toBeFalse()
        ->and($user->wantsChannel(NotificationCategory::Messages, 'whatsapp'))->toBeFalse();
});

it('ignores a chat app the user stopped', function () {
    $user = User::factory()->create(['notification_preferences' => null]);
    ContactChannel::factory()->for($user)->create(['is_primary' => true, 'stopped_at' => now()]);

    expect($user->wantsChannel(NotificationCategory::Orders, 'telegram'))->toBeFalse();
});

it('lets an explicit choice override the default', function () {
    $user = User::factory()->create(['notification_preferences' => ['orders' => ['push' => false]]]);

    expect($user->wantsChannel(NotificationCategory::Orders, 'push'))->toBeFalse()
        ->and($user->wantsChannel(NotificationCategory::Payments, 'push'))->toBeTrue();
});

it('regroups stored preferences by category and keeps an email opt-out', function () {
    $migration = require database_path('migrations/2026_12_12_120100_group_notification_preferences_by_category.php');
    $user = User::factory()->create(['notification_preferences' => [
        'payment_received' => ['push' => true, 'email' => true],
        'payment_confirmed' => ['email' => false],
        'message_received' => ['push' => false],
    ]]);

    $migration->up();

    expect($user->fresh()->notification_preferences)->toEqual([
        'payments' => ['push' => true, 'email' => false],
        'messages' => ['push' => false],
    ]);

    $migration->down();

    $prefs = $user->fresh()->notification_preferences;
    expect($prefs['payment_received'])->toEqual(['push' => true, 'email' => false])
        ->and($prefs['message_received'])->toEqual(['push' => false])
        ->and($prefs)->not->toHaveKey('payments');
});
