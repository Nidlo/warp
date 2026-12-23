<?php

declare(strict_types=1);

use App\Enums\ConsentSource;
use App\Models\ContactChannel;
use App\Models\DeliveryLog;
use App\Models\NotificationConsent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['messaging.telegram.bot_token' => '123:abc']);
    $this->user = User::factory()->client()->create(['quiet_hours_start' => '22:00:00', 'quiet_hours_end' => '07:00:00']);
    RateLimiter::clear('notification-test:'.$this->user->id);
});

const MATRIX_QUERY = '{ notificationMatrix { quietHoursStart quietHoursEnd rows { category label types cells { channel enabled available } } } }';

function setPreference(string $category, string $channel, bool $enabled): array
{
    return [
        'query' => 'mutation ($c: NotificationCategoryKey!, $ch: NotificationChannelKey!, $e: Boolean!) { setNotificationPreference(category: $c, channel: $ch, enabled: $e) { category cells { channel enabled available } } }',
        'variables' => ['c' => $category, 'ch' => $channel, 'e' => $enabled],
    ];
}

function cell(array $row, string $channel): array
{
    return collect($row['cells'])->firstWhere('channel', $channel);
}

it('returns every category by every channel with availability and quiet hours', function (): void {
    $response = $this->actingAs($this->user, 'sanctum')->postJson('/graphql', ['query' => MATRIX_QUERY]);

    $response->assertJsonStructure(['data' => ['notificationMatrix' => [
        'quietHoursStart', 'quietHoursEnd',
        'rows' => [['category', 'label', 'types', 'cells' => [['channel', 'enabled', 'available']]]],
    ]]]);

    $matrix = $response->json('data.notificationMatrix');
    expect($matrix['quietHoursStart'])->toBe('22:00')
        ->and($matrix['quietHoursEnd'])->toBe('07:00')
        ->and(array_column($matrix['rows'], 'category'))->toBe(['ORDERS', 'PAYMENTS', 'MESSAGES', 'REMINDERS', 'MARKETING'])
        ->and(array_column($matrix['rows'][0]['cells'], 'channel'))->toBe(['IN_APP', 'PUSH', 'EMAIL', 'SMS', 'TELEGRAM', 'WHATSAPP'])
        ->and($matrix['rows'][2]['types'])->toBe(['message_received']);

    expect(cell($matrix['rows'][0], 'IN_APP'))->toBe(['channel' => 'IN_APP', 'enabled' => true, 'available' => true])
        ->and(cell($matrix['rows'][0], 'TELEGRAM')['available'])->toBeFalse()
        ->and(cell($matrix['rows'][4], 'EMAIL')['enabled'])->toBeFalse();
});

it('saves a choice and records consent from settings', function (): void {
    ContactChannel::factory()->for($this->user)->create();

    $row = $this->actingAs($this->user, 'sanctum')
        ->postJson('/graphql', setPreference('MARKETING', 'TELEGRAM', true))
        ->json('data.setNotificationPreference');

    expect(cell($row, 'TELEGRAM'))->toBe(['channel' => 'TELEGRAM', 'enabled' => true, 'available' => true])
        ->and($this->user->fresh()->notification_preferences['marketing']['telegram'])->toBeTrue();

    $consent = NotificationConsent::query()->where('user_id', $this->user->id)->sole();
    expect($consent->category->value)->toBe('marketing')
        ->and($consent->channel)->toBe('telegram')
        ->and($consent->granted)->toBeTrue()
        ->and($consent->source)->toBe(ConsentSource::Settings);
});

it('records no consent when the choice does not change', function (): void {
    $this->actingAs($this->user, 'sanctum')->postJson('/graphql', setPreference('MARKETING', 'TELEGRAM', false));

    expect(NotificationConsent::query()->count())->toBe(0);
});

it('refuses to turn on a channel that is not connected', function (): void {
    $this->actingAs($this->user, 'sanctum')
        ->postJson('/graphql', setPreference('ORDERS', 'WHATSAPP', true))
        ->assertJsonPath('errors.0.message', 'Connect this app first.');

    expect($this->user->fresh()->notification_preferences)->toBeNull();
});

it('keeps in-app on', function (): void {
    $this->actingAs($this->user, 'sanctum')
        ->postJson('/graphql', setPreference('ORDERS', 'IN_APP', false))
        ->assertJsonPath('errors.0.message', "In-app notifications can't be turned off.");
});

it('sends a test message and logs it, three an hour', function (): void {
    ContactChannel::factory()->for($this->user)->create(['identifier' => '777']);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 5]])]);
    $send = ['query' => 'mutation { sendTestMessage(channel: TELEGRAM) }'];

    foreach (range(1, 3) as $_) {
        $this->actingAs($this->user, 'sanctum')->postJson('/graphql', $send)
            ->assertJsonPath('data.sendTestMessage', true);
    }

    $this->actingAs($this->user, 'sanctum')->postJson('/graphql', $send)
        ->assertJsonPath('errors.0.message', "You've sent a few tests already. Try again later.");

    Http::assertSentCount(3);
    $log = DeliveryLog::query()->where('user_id', $this->user->id)->first();
    expect(DeliveryLog::query()->count())->toBe(3)
        ->and($log->notification_id)->toBeNull()
        ->and($log->channel)->toBe('telegram')
        ->and($log->category)->toBe('test');
});

it('refuses a test on a channel the user cannot receive', function (): void {
    $this->actingAs($this->user, 'sanctum')
        ->postJson('/graphql', ['query' => 'mutation { sendTestMessage(channel: WHATSAPP) }'])
        ->assertJsonPath('errors.0.message', 'Connect this app first.');
});

it('requires sign-in', function (): void {
    $this->postJson('/graphql', ['query' => MATRIX_QUERY])
        ->assertJsonPath('errors.0.message', 'Unauthenticated.');
});
