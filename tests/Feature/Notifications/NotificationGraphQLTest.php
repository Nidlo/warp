<?php

declare(strict_types=1);

use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function authenticatedGraphQL(User $user, string $query, array $variables = []): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->postJson('/graphql', [
        'query' => $query,
        'variables' => $variables,
    ]);
}

it('returns paginated notifications for authenticated user', function () {
    $user = User::factory()->client()->create();
    Notification::factory()->count(3)->create(['user_id' => $user->id]);
    // Other user's notifications should not be returned
    Notification::factory()->count(2)->create();

    $response = authenticatedGraphQL($user, '
        query {
            myNotifications(first: 10, page: 1) {
                data {
                    id
                    type
                    typeLabel
                    typeIcon
                    title
                    body
                    readAt
                    createdAt
                }
                paginatorInfo {
                    count
                    hasMorePages
                }
            }
        }
    ');

    $response->assertOk()
        ->assertJsonCount(3, 'data.myNotifications.data')
        ->assertJsonPath('data.myNotifications.paginatorInfo.hasMorePages', false);
});

it('returns correct unread notifications count', function () {
    $user = User::factory()->client()->create();
    Notification::factory()->count(5)->create(['user_id' => $user->id]);
    Notification::factory()->read()->count(2)->create(['user_id' => $user->id]);

    $response = authenticatedGraphQL($user, '
        query {
            unreadNotificationsCount
        }
    ');

    $response->assertOk()
        ->assertJsonPath('data.unreadNotificationsCount', 5);
});

it('marks a single notification as read', function () {
    $user = User::factory()->client()->create();
    $notification = Notification::factory()->create(['user_id' => $user->id]);

    $response = authenticatedGraphQL($user, '
        mutation MarkNotificationRead($id: ID!) {
            markNotificationRead(id: $id) {
                id
                readAt
            }
        }
    ', ['id' => $notification->id]);

    $response->assertOk();
    expect($response->json('data.markNotificationRead.readAt'))->not->toBeNull();
    expect($notification->fresh()->read_at)->not->toBeNull();
});

it('marks all notifications as read', function () {
    $user = User::factory()->client()->create();
    Notification::factory()->count(5)->create(['user_id' => $user->id]);

    $response = authenticatedGraphQL($user, '
        mutation {
            markAllNotificationsRead
        }
    ');

    $response->assertOk()
        ->assertJsonPath('data.markAllNotificationsRead', true);

    expect($user->notifications()->whereNull('read_at')->count())->toBe(0);
});

it('cannot read another user notification', function () {
    $user = User::factory()->client()->create();
    $otherUser = User::factory()->client()->create();
    $notification = Notification::factory()->create(['user_id' => $otherUser->id]);

    $response = authenticatedGraphQL($user, '
        mutation MarkNotificationRead($id: ID!) {
            markNotificationRead(id: $id) {
                id
            }
        }
    ', ['id' => $notification->id]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('registers FCM token', function () {
    $user = User::factory()->client()->create();

    $response = authenticatedGraphQL($user, '
        mutation RegisterFcmToken($token: String!) {
            registerFcmToken(token: $token)
        }
    ', ['token' => 'test-fcm-token-12345']);

    $response->assertOk()
        ->assertJsonPath('data.registerFcmToken', true);

    expect($user->fresh()->fcm_token)->toBe('test-fcm-token-12345');
});

it('updates notification preferences', function () {
    $user = User::factory()->client()->create(['phone' => '+233241234567']);

    $set = fn (string $category, string $channel, bool $enabled) => authenticatedGraphQL($user, '
        mutation ($c: NotificationCategoryKey!, $ch: NotificationChannelKey!, $e: Boolean!) {
            setNotificationPreference(category: $c, channel: $ch, enabled: $e) {
                category
                cells { channel enabled }
            }
        }
    ', ['c' => $category, 'ch' => $channel, 'e' => $enabled]);

    $set('ORDERS', 'EMAIL', false)->assertOk()->assertJsonPath('data.setNotificationPreference.cells.2', ['channel' => 'EMAIL', 'enabled' => false]);
    $set('MESSAGES', 'SMS', true)->assertOk()->assertJsonPath('data.setNotificationPreference.cells.3', ['channel' => 'SMS', 'enabled' => true]);

    $prefs = $user->fresh()->notification_preferences;
    expect($prefs['orders']['email'])->toBeFalse()
        ->and($prefs['messages']['sms'])->toBeTrue();
});

it('updates quiet hours', function () {
    $user = User::factory()->client()->create();

    $response = authenticatedGraphQL($user, '
        mutation UpdateQuietHours($start: String, $end: String) {
            updateQuietHours(start: $start, end: $end)
        }
    ', ['start' => '22:00', 'end' => '07:00']);

    $response->assertOk()
        ->assertJsonPath('data.updateQuietHours', true);

    $updated = $user->fresh();
    expect($updated->quiet_hours_start)->toBe('22:00:00')
        ->and($updated->quiet_hours_end)->toBe('07:00:00');
});

it('exposes quiet hours on the notification matrix', function () {
    $user = User::factory()->client()->create([
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '07:00',
    ]);

    $response = authenticatedGraphQL($user, '
        query {
            notificationMatrix {
                quietHoursStart
                quietHoursEnd
            }
        }
    ');

    $response->assertOk()
        ->assertJsonPath('data.notificationMatrix.quietHoursStart', '22:00')
        ->assertJsonPath('data.notificationMatrix.quietHoursEnd', '07:00');
});

it('returns null quiet hours when no window is set', function () {
    $user = User::factory()->client()->create([
        'quiet_hours_start' => null,
        'quiet_hours_end' => null,
    ]);

    $response = authenticatedGraphQL($user, '
        query {
            notificationMatrix {
                quietHoursStart
                quietHoursEnd
            }
        }
    ');

    $response->assertOk()
        ->assertJsonPath('data.notificationMatrix.quietHoursStart', null)
        ->assertJsonPath('data.notificationMatrix.quietHoursEnd', null);
});
